<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ServiceProvider;
use App\Services\ProviderEvents;
use App\Services\ProviderWork;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ProviderSettingsController extends Controller
{
    public const VARIANTS = ['sidebar_light', 'sidebar_dark', 'login_light', 'login_dark'];

    public function save(Request $request, ProviderWork $work): JsonResponse
    {
        $data = $request->validate([
            'name' => 'sometimes|required|string|max:200',
            'specialty' => 'sometimes|nullable|string|max:200',
            'contact_phone' => 'sometimes|nullable|string|max:40',
            'contact_email' => 'sometimes|nullable|email:rfc|max:254',
            'brand_color' => ['sometimes', 'nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/D'],
            'email_events' => 'sometimes|array|max:5',
            'email_events.*' => ['required', 'distinct', Rule::in(ProviderEvents::PREFERENCES)],
        ]);
        $work->locked($request->user()->serviceProvider->id, fn (ServiceProvider $provider) => $provider->update($data));

        return response()->json(['message' => 'تم حفظ الإعدادات.']);
    }

    public function saveLogo(Request $request, ProviderWork $work, string $variant): JsonResponse
    {
        abort_unless(in_array($variant, self::VARIANTS, true), 404);
        $providerId = $request->user()->serviceProvider->id;
        $file = $request->isMethod('POST')
            ? $request->validate(['logo' => 'required|image|mimes:png,jpg,jpeg,webp|max:256|dimensions:max_width=4096,max_height=4096'])['logo']
            : null;
        $work->locked($providerId, function (ServiceProvider $provider) use ($file, $variant) {
            $logos = $provider->brand_logos ?? [];
            $oldPath = $logos[$variant] ?? null;
            if ($file) {
                $path = $file->store("provider-logos/{$provider->id}", 'local');
                abort_unless($path, 503, 'تعذر رفع الشعار.');
                $logos[$variant] = $path;
            } else {
                unset($logos[$variant]);
            }
            $provider->update(['brand_logos' => $logos]);
            if ($oldPath) {
                DB::afterCommit(fn () => Storage::disk('local')->delete($oldPath));
            }
        });

        return response()->json(['message' => 'تم تحديث الشعار.']);
    }

    public function logo(Request $request, string $variant): StreamedResponse
    {
        abort_unless(in_array($variant, self::VARIANTS, true), 404);

        return $this->image($request->user()->serviceProvider, $variant);
    }

    public function publicLogo(string $key, string $variant): StreamedResponse
    {
        abort_unless(in_array($variant, ['login_light', 'login_dark'], true), 404);
        $provider = ServiceProvider::where('brand_key', $key)->where('is_active', true)
            ->whereHas('user', fn ($user) => $user->where('is_active', true))->firstOrFail();

        return $this->image($provider, $variant);
    }

    private function image(ServiceProvider $provider, string $variant): StreamedResponse
    {
        $path = $provider->brand_logos[$variant] ?? null;
        abort_unless($path && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, headers: ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
