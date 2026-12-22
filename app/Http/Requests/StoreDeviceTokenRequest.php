<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\DevicePlatform;
use Illuminate\Validation\Rule;

final class StoreDeviceTokenRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeText = ['token', 'platform'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            // The FCM/APNs registration token. Not unique-validated: re-sending the
            // same token is the normal case (the app registers on every launch) and
            // a device that changes hands must move to the new account, not 422.
            'token' => ['required', 'string', 'max:255'],
            'platform' => ['required', Rule::enum(DevicePlatform::class)],
        ];
    }
}
