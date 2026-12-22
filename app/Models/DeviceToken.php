<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\DevicePlatform;
use App\Support\ClientDevice;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Where one installed app or browser receives push notifications.
 *
 * @property array<string, mixed>|null $device
 */
final class DeviceToken extends BaseModel
{
    protected $fillable = [
        'user_id', 'personal_access_token_id', 'token', 'platform', 'device', 'ip_address',
        'locale', 'last_used_at', 'last_push_at',
    ];

    protected function casts(): array
    {
        return ['device' => 'array', 'last_used_at' => 'datetime', 'last_push_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function clientDevice(): ClientDevice
    {
        return $this->device === null
            ? ClientDevice::of(DevicePlatform::tryFrom($this->platform))
            : ClientDevice::fromArray($this->device);
    }
}
