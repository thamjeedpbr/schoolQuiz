<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\SignInMethod;
use App\Models\SignIn;
use App\Models\Student;
use App\Models\User;
use App\Support\ClientDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Notes that an account signed in, and how, for the admin student page.
 *
 * Also moves `users.last_active_at`, so every way in - not only the password
 * form - counts as the account's last sign-in.
 */
final class RecordSignIn
{
    public function __invoke(
        User $user,
        ?Student $student,
        SignInMethod $method,
        ?string $deviceName = null,
        ?Request $request = null,
    ): SignIn {
        $user->forceFill(['last_active_at' => now()])->save();

        $userAgent = $request?->userAgent();

        return SignIn::query()->create([
            'user_id' => $user->id,
            'student_id' => $student?->id,
            'method' => $method,
            'device_name' => $deviceName === null ? null : Str::limit($deviceName, 97),
            'device' => $request === null ? null : ClientDevice::fromRequest($request, $deviceName)->toArray(),
            'ip_address' => $request?->ip(),
            'user_agent' => $userAgent === null ? null : Str::limit(mb_scrub($userAgent, 'UTF-8'), 252),
        ]);
    }
}
