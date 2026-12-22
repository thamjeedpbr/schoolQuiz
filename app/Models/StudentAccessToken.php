<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\ClientDevice;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A Sanctum token that knows which student it acts as.
 *
 * Carrying the student on the credential rather than in a request parameter is
 * what makes it impossible for one child's token to read or write another child's
 * data - there is nothing for a client to change.
 *
 * A token with no student is an account-level token: it can list the students and
 * mint a student token, and nothing else.
 *
 * @property array<string, mixed>|null $device
 * @property string|null $ip_address
 * @property string|null $user_agent
 */
final class StudentAccessToken extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    protected $casts = [
        'abilities' => 'json',
        'last_used_at' => 'datetime',
        'expires_at' => 'datetime',
        'device' => 'array',
    ];

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /**
     * Where this sign-in's notifications go, when they are switched on.
     *
     * @return HasOne<DeviceToken, $this>
     */
    public function pushDevice(): HasOne
    {
        return $this->hasOne(DeviceToken::class, 'personal_access_token_id');
    }

    public function clientDevice(): ClientDevice
    {
        return $this->device === null
            ? ClientDevice::guess($this->user_agent, $this->name)
            : ClientDevice::fromArray($this->device);
    }

    /** Saves what the request says about the device, when it says something new. */
    public function rememberDevice(ClientDevice $device, Request $request): void
    {
        // A request that says next to nothing does not wipe what an earlier one said.
        // Compared as objects: MySQL returns JSON keys in its own order.
        if (($this->device === null || $device->isDetailed())
            && $device != ClientDevice::fromArray($this->device ?? [])) {
            $this->device = $device->toArray();
        }

        $this->ip_address = $request->ip();
        $this->user_agent = $request->userAgent() === null
            ? null
            : Str::limit(mb_scrub($request->userAgent(), 'UTF-8'), 252);

        if ($this->isDirty(['device', 'ip_address', 'user_agent'])) {
            $this->save();
        }
    }
}
