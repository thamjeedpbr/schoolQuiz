<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\DevicePlatform;
use App\Http\Requests\StoreDeviceTokenRequest;
use App\Models\DeviceToken;
use App\Models\StudentAccessToken;
use App\Support\ClientDevice;
use App\Support\Locale;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where push notifications get delivered.
 *
 * A device belongs to the ACCOUNT, not to a child: one tablet shared by three
 * siblings is one device, and a notification about any of them lands on it.
 *
 * @group Devices and notifications
 */
final class DeviceController extends BaseController
{
    /**
     * Register, or re-register, this device.
     *
     * Idempotent by token. The app calls this on every launch, and a phone that
     * changes hands has to move to whoever is signed in now rather than keep
     * pushing a stranger's child's results to them.
     *
     * Send Accept-Language: a push arrives in the language the app was in at its
     * last registration, because the phone shows it before the app can choose.
     *
     * A sign-in has one push token, so registering a new one - Firebase replaces
     * them, an app update being one reason - drops the one it had before.
     */
    public function store(StoreDeviceTokenRequest $request): JsonResponse
    {
        $token = $request->string('token')->value();
        $platform = DevicePlatform::from($request->string('platform')->value());

        $signIn = $request->user()->currentAccessToken();
        $signIn = $signIn instanceof StudentAccessToken ? $signIn : null;

        $client = ClientDevice::fromRequest($request, $signIn?->name);

        $device = DeviceToken::query()->updateOrCreate(
            ['token' => $token],
            [
                'user_id' => $request->user()->id,
                'personal_access_token_id' => $signIn?->id,
                'platform' => $platform->value,
                // The body names the platform outright; the rest must agree with it.
                'device' => ($client->platform === $platform ? $client : ClientDevice::of($platform))->toArray(),
                'ip_address' => $request->ip(),
                'locale' => Locale::current(),
                'last_used_at' => now(),
            ],
        );

        if ($signIn !== null) {
            DeviceToken::query()
                ->where('personal_access_token_id', $signIn->id)
                ->whereKeyNot($device->id)
                ->delete();
        }

        return $this->ok([
            'id' => $device->id,
            'platform' => $device->platform,
        ], 'Device registered.');
    }

    /**
     * Stop pushing to this device - what the app calls when the user signs out.
     *
     * Scoped to the caller's own devices, so a leaked token cannot be used to
     * silence somebody else's phone.
     */
    public function destroy(Request $request): JsonResponse
    {
        $request->validate(['token' => ['required', 'string', 'max:255']]);

        $request->user()->deviceTokens()
            ->where('token', $request->string('token')->value())
            ->delete();

        // Not a 404 when it was already gone: unregistering is something the app
        // does while signing out, and it must not fail on a retry.
        return $this->ok(null, 'Device removed.');
    }
}
