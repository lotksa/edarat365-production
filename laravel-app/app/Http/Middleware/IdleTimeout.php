<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class IdleTimeout
{
    public const DEFAULT_MINUTES = 45;

    public const ACTIVITY_INTERVAL_SECONDS = 15;

    public static function minutes(): int
    {
        $settings = Setting::getByKey('auth_settings');
        $value = filter_var($settings['idle_timeout_minutes'] ?? null, FILTER_VALIDATE_INT);

        return $value === false ? self::DEFAULT_MINUTES : max(1, min(1440, $value));
    }

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if (! $token instanceof PersonalAccessToken || ! $token->exists) {
            return $next($request);
        }

        $now = now()->startOfSecond();
        $minutes = self::minutes();
        $lastActivity = $token->last_used_at ?? $token->created_at;
        $deadline = $lastActivity->copy()->addMinutes($minutes);

        if ($deadline->lte($now)) {
            // Keep the token expired even if the idle window is increased later.
            // A concurrent activity update must not be overwritten.
            $token->newQuery()->whereKey($token->getKey())
                ->where('last_used_at', $token->last_used_at)
                ->update(['expires_at' => $now->copy()->subSecond()]);

            return response()->json([
                'message' => 'انتهت الجلسة بسبب عدم النشاط. يرجى تسجيل الدخول مرة أخرى.',
                'reason' => 'idle_timeout',
            ], 401, ['Cache-Control' => 'private, no-store']);
        }

        $response = $next($request);

        // Only the interaction endpoint records activity. Reads from polling,
        // page reloads and notification refreshes use the existing deadline.
        if ($request->routeIs('auth.activity') && $response->isSuccessful()) {
            $activityAt = $now->copy()->subSeconds($request->integer('age_seconds'));
            if ($activityAt->gt($lastActivity)) {
                $token->newQuery()->whereKey($token->getKey())
                    ->where(fn ($query) => $query->whereNull('last_used_at')->orWhere('last_used_at', '<', $activityAt))
                    ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', $now))
                    ->update(['last_used_at' => $activityAt]);
                $deadline = $activityAt->copy()->addMinutes($minutes);
            }
        }

        $response->headers->set('X-Session-Idle-Timeout', (string) ($minutes * 60));
        $response->headers->set('X-Session-Idle-Remaining', (string) max(0, $deadline->getTimestamp() - now()->getTimestamp()));
        if ($request->is('api/v1/auth/me', 'api/v1/auth/activity')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
