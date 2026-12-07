<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\IdleTimeout;
use App\Models\ActivityLog;
use App\Models\LoginOtp;
use App\Models\Owner;
use App\Models\SecurityAuditLog;
use App\Models\User;
use App\Scopes\AssociationScope;
use App\Services\AssociationContext;
use App\Services\OtpService;
use App\Services\TurnstileService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    /** Account lockout: 5 failed attempts → 30 minutes. */
    private const MAX_FAILED_ATTEMPTS = 5;
    private const LOCKOUT_MINUTES = 30;

    public function __construct(
        private readonly OtpService $otp,
        private readonly TurnstileService $turnstile,
    ) {}

    /**
     * Public endpoint exposing the Turnstile site_key + per-page flags so the
     * SPA knows whether (and where) to render the widget. Never returns the
     * secret_key.
     */
    public function turnstileConfig(): JsonResponse
    {
        return response()->json($this->turnstile->publicConfig());
    }

    /**
     * Public endpoint returning the idle timeout window in seconds so the SPA
     * can keep its activity timer in sync with the server-side configuration.
     */
    public function sessionConfig(): JsonResponse
    {
        $seconds = IdleTimeout::minutes() * 60;

        return response()->json([
            'idle_timeout_seconds' => $seconds,
            'idle_warning_seconds' => max(30, min(120, (int) ($seconds * 0.1))),
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function activity(Request $request): \Illuminate\Http\Response
    {
        $request->validate(['age_seconds' => ['required', 'integer', 'min:0', 'max:'.IdleTimeout::ACTIVITY_INTERVAL_SECONDS]]);

        return response()->noContent();
    }

    /**
     * Public endpoint exposing which identifier channels are enabled on the
     * login page. Read by the SPA before rendering so it can hide the
     * Email / Phone tabs (or even the tab strip entirely if only one method
     * is allowed). The administrator controls these flags from
     * Settings → Login Page Settings (auth_settings.allow_*_login).
     *
     * SAFETY: if both flags end up false in the DB (should never happen —
     * the SettingsController validates this — but defensive belt) we
     * fall back to allowing email so the platform never becomes unusable.
     */
    public function loginConfig(): JsonResponse
    {
        try {
            $cfg = \App\Models\Setting::getByKey('auth_settings', []);
        } catch (\Throwable $e) {
            $cfg = [];
        }
        $email = (bool) ($cfg['allow_email_login'] ?? true);
        $phone = (bool) ($cfg['allow_phone_login'] ?? true);
        if (!$email && !$phone) { $email = true; }
        $default = $cfg['default_login_method'] ?? 'email';
        if (!in_array($default, ['email', 'phone'], true)) { $default = 'email'; }
        if ($default === 'email' && !$email) { $default = 'phone'; }
        if ($default === 'phone' && !$phone) { $default = 'email'; }
        return response()->json([
            'allow_email_login' => $email,
            'allow_phone_login' => $phone,
            'default_login_method' => $default,
        ]);
    }

    /**
     * Public endpoint used by the SPA to check whether an identifier (email
     * or phone) corresponds to a registered admin user BEFORE asking the
     * server to send a verification code. The platform owner explicitly
     * wants the user to be told "Account not registered, please contact the
     * administrator" rather than the silently-pretend-success behaviour
     * `requestOtp` uses against bot enumeration.
     *
     * Same Turnstile gate + IP throttle apply as on `request-otp` so this
     * endpoint cannot be abused for mass user enumeration: an attacker
     * must solve a fresh challenge for every probe.
     */
    public function checkIdentity(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
        ]);

        // Bot defense — same gate as `request-otp`. Each token is single-use
        // so an attacker can't mass-probe identifiers from a single solve.
        $this->turnstile->assertVerified($request, $this->turnstilePage($request));

        $identifier = $this->normalize($payload['identifier']);
        $channel = $this->otp->detectChannel($identifier);

        // Honor the admin-configured login channel toggles. If the admin has
        // disabled email login and the supplied identifier is an email, we
        // tell the SPA so it can surface a clear "method disabled" error
        // instead of falsely claiming the account is unregistered.
        [$allowEmail, $allowPhone] = $this->loginChannels($request);

        if ($channel === OtpService::CHANNEL_EMAIL && !$allowEmail) {
            SecurityAuditLog::record('auth.identity.check', 'failed', [
                'reason' => 'method_disabled', 'channel' => $channel,
            ], null, $identifier, null, $request);
            return response()->json([
                'registered' => false,
                'reason' => 'method_disabled',
                'channel' => $channel,
            ], 422);
        }
        if ($channel === OtpService::CHANNEL_PHONE && !$allowPhone) {
            SecurityAuditLog::record('auth.identity.check', 'failed', [
                'reason' => 'method_disabled', 'channel' => $channel,
            ], null, $identifier, null, $request);
            return response()->json([
                'registered' => false,
                'reason' => 'method_disabled',
                'channel' => $channel,
            ], 422);
        }

        $user = $this->findUserByIdentifier($identifier, $request);
        $registered = (bool) $user;

        SecurityAuditLog::record('auth.identity.check', $registered ? 'success' : 'failed', [
            'channel' => $channel,
            'registered' => $registered,
        ], $user, $identifier, null, $request);

        return response()->json([
            'registered' => $registered,
            'channel' => $channel,
        ]);
    }

    private function normalize(string $identifier): string
    {
        return Str::lower(trim($identifier));
    }

    private function findUserByIdentifier(string $identifier, Request $request): ?User
    {
        $portal = $request->route('auth_portal');
        if ($portal === 'provider') {
            return User::where('email', $identifier)->where('role', 'service_provider')->where('is_active', true)
                ->whereHas('serviceProvider', fn ($provider) => $provider->where('is_active', true))->first();
        }

        $user = User::query()
            ->where('email', $identifier)
            ->orWhere('phone', $identifier)
            ->first();

        if ($portal) {
            if (! $user || $user->portal() !== $portal || $user->is_active === false) return null;
            $profiles = Owner::where('user_id', $user->id)->limit(2)->get(['status', 'association_id']);
            if ($profiles->count() !== 1 || $profiles[0]->status !== 'active') return null;
            $endowment = $profiles[0]->association?->section === AssociationContext::ENDOWMENTS;
            if ($endowment !== ($portal === 'endowment')) return null;
        } elseif (in_array($user?->portal(), ['endowment', 'provider'], true)) {
            return null;
        }

        return $user;
    }

    private function loginChannels(Request $request): array
    {
        if ($request->route('auth_portal') === 'provider') {
            return [true, false];
        }

        $config = $this->loginConfig()->getData(true);

        return [$config['allow_email_login'], $config['allow_phone_login']];
    }

    private function loginPurpose(Request $request): string
    {
        return match ($request->route('auth_portal')) {
            'owner' => OtpService::PURPOSE_OWNER_LOGIN,
            'endowment' => OtpService::PURPOSE_ENDOWMENT_LOGIN,
            'provider' => OtpService::PURPOSE_PROVIDER_LOGIN,
            default => OtpService::PURPOSE_LOGIN,
        };
    }

    private function turnstilePage(Request $request): string
    {
        return $request->route('auth_portal') ? TurnstileService::PAGE_OWNER_LOGIN : TurnstileService::PAGE_ADMIN_LOGIN;
    }

    /**
     * Throws if the user account is locked.
     */
    private function assertNotLocked(?User $user, ?string $identifier = null): void
    {
        if (!$user) return;
        if ($user->locked_until && now()->lt($user->locked_until)) {
            $minutes = (int) ceil(now()->diffInSeconds($user->locked_until) / 60);
            SecurityAuditLog::record('auth.login.blocked', 'failed', [
                'reason'  => 'account_locked',
                'minutes' => $minutes,
            ], $user, $identifier);

            throw ValidationException::withMessages([
                'identifier' => "تم قفل الحساب مؤقتاً بسبب محاولات تسجيل دخول فاشلة. حاول بعد {$minutes} دقيقة.",
            ]);
        }
    }

    private function recordFailedAttempt(?User $user, string $event, ?string $identifier = null): void
    {
        if ($user) {
            $attempts = (int) ($user->failed_login_attempts ?? 0) + 1;
            $update = [
                'failed_login_attempts' => $attempts,
                'last_failed_login_at'  => now(),
            ];
            if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
                $update['locked_until'] = now()->addMinutes(self::LOCKOUT_MINUTES);
                SecurityAuditLog::record('auth.lockout', 'success', [
                    'attempts'        => $attempts,
                    'locked_minutes'  => self::LOCKOUT_MINUTES,
                ], $user, $identifier);
            }
            DB::table('users')->where('id', $user->id)->update($update);
        }

        SecurityAuditLog::record($event, 'failed', [
            'identifier_present' => (bool) $identifier,
        ], $user, $identifier);
    }

    private function recordSuccessfulLogin(User $user, Request $request, string $event = 'auth.login.success'): void
    {
        DB::table('users')->where('id', $user->id)->update([
            'failed_login_attempts' => 0,
            'locked_until'          => null,
            'last_login_at'         => now(),
            'last_login_ip'         => $request->ip(),
        ]);

        SecurityAuditLog::record($event, 'success', [], $user, $user->email ?? $user->phone, null, $request);

        $this->recordSessionActivity($user, $request, 'login', 'تسجيل دخول إلى النظام', ['event' => $event]);
    }

    private function recordSessionActivity(User $user, Request $request, string $action, string $description, array $details = []): void
    {
        $entry = new ActivityLog([
            'subject_type' => 'user',
            'subject_id'   => $user->id,
            'action'       => $action,
            'description'  => $description,
            'performer'    => $user->name,
            'performer_id' => $user->id,
            'new_values'   => [
                'ip'      => $request->ip(),
                'agent'   => substr((string) $request->userAgent(), 0, 255),
            ] + $details,
        ]);

        $portal = $user->portal();
        if ($portal === 'endowment') {
            $entry->section = AssociationContext::ENDOWMENTS;
            $entry->association_id = Owner::withoutGlobalScope(AssociationScope::class)->where('user_id', $user->id)->value('association_id');
        } elseif (in_array($portal, ['owner', 'provider'], true)) {
            $entry->section = AssociationContext::OWNERS;
        }

        $entry->save();
    }

    public function requestOtp(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'purpose'    => ['nullable', 'in:login'],
        ]);

        // Bot defense — runs BEFORE we touch the DB or send any SMS/email so an
        // attacker cannot use this endpoint to enumerate accounts or pump SMS.
        $this->turnstile->assertVerified($request, $this->turnstilePage($request));

        $identifier = $this->normalize($payload['identifier']);
        $purpose = $this->loginPurpose($request);
        $channel = $this->otp->detectChannel($identifier);

        // Enforce the admin-configured login-method toggles BEFORE looking the
        // user up — if the channel is disabled there is no point in revealing
        // anything else. Tied to auth_settings.allow_email_login /
        // allow_phone_login (managed at Settings → Login Page Settings).
        [$allowEmail, $allowPhone] = $this->loginChannels($request);
        if (($channel === OtpService::CHANNEL_EMAIL && !$allowEmail)
            || ($channel === OtpService::CHANNEL_PHONE && !$allowPhone)) {
            SecurityAuditLog::record('auth.otp.requested', 'failed', [
                'reason' => 'method_disabled',
                'channel' => $channel,
            ], null, $identifier, null, $request);
            throw ValidationException::withMessages([
                'identifier' => 'تم تعطيل تسجيل الدخول عبر هذه الطريقة، يرجى استخدام الطريقة الأخرى',
            ]);
        }

        $user = $this->findUserByIdentifier($identifier, $request);
        if (!$user) {
            // The platform owner has explicitly opted IN to user-enumeration on
            // the login page ("الحساب غير مسجل يرجى مراجعة الإدارة"). Turnstile
            // + IP throttle on the route make automated probing impractical.
            SecurityAuditLog::record('auth.otp.requested', 'failed', [
                'reason' => 'unknown_identifier',
            ], null, $identifier, null, $request);

            throw ValidationException::withMessages([
                'identifier' => 'الحساب غير مسجل، يرجى مراجعة الإدارة',
            ]);
        }

        $this->assertNotLocked($user, $identifier);

        // SECURITY: cooldown to prevent OTP spam / SMS pumping against a real
        // account. 30s between requests for the same identifier.
        $cooldownKey = 'otp_cooldown:' . sha1($identifier . '|' . $purpose);
        if (cache()->has($cooldownKey)) {
            // A newer consumed/expired challenge must not reopen an older code.
            $existingOtp = LoginOtp::where('identifier', $identifier)
                ->where('purpose', $purpose)->latest('id')->first();
            SecurityAuditLog::record('auth.otp.requested', 'failed', [
                'reason' => 'cooldown',
            ], $user, $identifier, null, $request);
            return response()->json([
                'message'           => 'Please wait before requesting another code',
                'channel'           => $channel,
                'purpose'           => $purpose,
                'masked_identifier' => $this->maskIdentifier($identifier, $channel),
                ...$this->otpTiming($existingOtp),
                'delivered'         => false,
                'delivery_status'   => 'cooldown',
                'retry_after_seconds' => max(1, min(30, (int) cache()->get($cooldownKey) - now()->timestamp)),
            ]);
        }
        cache()->put($cooldownKey, now()->addSeconds(30)->timestamp, now()->addSeconds(30));

        $otp = $this->otp->createOtp($identifier, $channel, $purpose, 10);
        $delivery = $this->otp->send($otp, $user->name);
        $accepted = (bool) ($delivery['sent'] ?? false);

        SecurityAuditLog::record('auth.otp.requested', $accepted ? 'success' : 'failed', [
            'channel' => $channel,
            'purpose' => $purpose,
            ...($accepted ? [] : ['reason' => 'delivery_failed']),
        ], $user, $identifier, null, $request);

        $response = [
            // SMTP acceptance is not confirmation that the recipient's inbox received it.
            'message'           => $accepted ? 'Verification code submitted for delivery' : 'Verification code could not be sent. Please try again shortly.',
            'channel'           => $channel,
            'purpose'           => $purpose,
            'masked_identifier' => $this->maskIdentifier($identifier, $channel),
            ...$this->otpTiming($otp),
            'delivered'         => $accepted,
            'delivery_status'   => $accepted ? 'accepted' : 'failed',
            'retry_after_seconds' => 30,
        ];

        $previewCode = $this->otp->previewCode($otp);
        if ($previewCode !== null) {
            $response['otp_preview'] = $previewCode;
        }

        return response()->json($response, $accepted ? 200 : 503);
    }

    private function otpTiming(?LoginOtp $otp): array
    {
        $serverTime = now();
        $expiresAt = $otp?->expires_at;
        if (!$expiresAt || $otp?->used_at !== null || $expiresAt->lessThanOrEqualTo($serverTime)) {
            $expiresAt = $serverTime;
        }

        return [
            'expires_in_seconds' => max(0, (int) ceil($serverTime->diffInSeconds($expiresAt, false))),
            'expires_at' => $expiresAt->toIso8601String(),
            'server_time' => $serverTime->toIso8601String(),
        ];
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'identifier' => ['required', 'string', 'max:255'],
            'code'       => ['required', 'string', 'regex:/^[0-9]{4,6}$/'],
            'purpose'    => ['nullable', 'in:login'],
        ]);

        $identifier = $this->normalize($payload['identifier']);
        $purpose = $this->loginPurpose($request);
        $code = $payload['code'];

        $user = $this->findUserByIdentifier($identifier, $request);
        $this->assertNotLocked($user, $identifier);

        $otp = LoginOtp::query()
            ->where('identifier', $identifier)
            ->where('purpose', $purpose)
            ->latest('id')
            ->first();

        if (!$otp || !$user || $otp->used_at !== null || !($otp->expires_at?->isFuture())) {
            $this->recordFailedAttempt($user, 'auth.otp.failed', $identifier);
            throw ValidationException::withMessages([
                'code' => 'الرمز غير صحيح أو منتهي الصلاحية',
            ]);
        }

        // Track attempts on the OTP itself; invalidate after MAX_VERIFY_ATTEMPTS.
        if ($otp->attempts >= OtpService::MAX_VERIFY_ATTEMPTS) {
            $otp->update(['used_at' => now()]);
            SecurityAuditLog::record('auth.otp.exhausted', 'failed', [
                'attempts' => $otp->attempts,
            ], $user, $identifier, null, $request);
            throw ValidationException::withMessages([
                'code' => 'تم تجاوز الحد الأقصى لمحاولات إدخال الرمز. اطلب رمزاً جديداً.',
            ]);
        }

        if (!$this->otp->verifyCode($otp, $code)) {
            $otp->increment('attempts');
            $this->recordFailedAttempt($user, 'auth.otp.failed', $identifier);
            throw ValidationException::withMessages([
                'code' => 'الرمز غير صحيح أو منتهي الصلاحية',
            ]);
        }

        $otp->update(['used_at' => now()]);

        $this->recordSuccessfulLogin($user, $request, 'auth.login.otp.success');
        $token = $user->createToken('web')->plainTextToken;

        return response()->json([
            'message' => 'Authenticated with OTP',
            'token'   => $token,
            'user'    => $user,
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'identifier' => ['required_without:email', 'string', 'max:255'],
            'email'      => ['required_without:identifier', 'string'],
            'password'   => ['required', 'string', 'min:1'],
        ]);

        $this->turnstile->assertVerified($request, $this->turnstilePage($request));

        $rawIdentifier = $credentials['identifier'] ?? $credentials['email'];
        $identifier = $this->normalize($rawIdentifier);

        $user = $this->findUserByIdentifier($identifier, $request);
        $this->assertNotLocked($user, $identifier);

        // Constant-time check even if user not found (avoid user-enumeration via timing).
        $valid = false;
        if ($user) {
            $valid = Hash::check($credentials['password'], (string) $user->password);
        } else {
            // dummy compare to keep timing similar
            Hash::check($credentials['password'], '$2y$12$' . str_repeat('a', 53));
        }

        if (!$user || !$valid) {
            $this->recordFailedAttempt($user, 'auth.login.failed', $identifier);
            throw ValidationException::withMessages([
                'identifier' => 'البيانات غير صحيحة',
            ]);
        }

        if ($user->is_active === false) {
            SecurityAuditLog::record('auth.login.failed', 'failed', [
                'reason' => 'account_inactive',
            ], $user, $identifier, null, $request);
            throw ValidationException::withMessages([
                'identifier' => 'الحساب غير مفعل. تواصل مع الإدارة.',
            ]);
        }

        $this->recordSuccessfulLogin($user, $request);

        $token = $user->createToken('web')->plainTextToken;

        return response()->json([
            'message' => 'Authenticated',
            'token'   => $token,
            'user'    => $user,
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $user?->currentAccessToken()?->delete();

        if ($user) {
            SecurityAuditLog::record('auth.logout', 'success', [], $user, $user->email ?? $user->phone, null, $request);

            $this->recordSessionActivity($user, $request, 'logout', 'تسجيل خروج من النظام');
        }

        return response()->json([
            'message' => 'Logged out',
        ]);
    }

    private function maskIdentifier(string $identifier, string $channel): string
    {
        if ($channel === OtpService::CHANNEL_EMAIL) {
            $parts = explode('@', $identifier);
            $name = $parts[0] ?? '';
            $domain = $parts[1] ?? '';
            $maskedName = strlen($name) <= 2 ? $name : substr($name, 0, 2) . str_repeat('*', max(0, strlen($name) - 2));
            return $maskedName . '@' . $domain;
        }

        $digits = preg_replace('/\D/', '', $identifier);
        $len = strlen($digits);
        if ($len < 4) return $digits;
        return str_repeat('*', $len - 4) . substr($digits, -4);
    }

}
