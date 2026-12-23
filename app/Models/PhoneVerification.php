<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PhoneVerificationMethod;
use App\Enums\PhoneVerificationPurpose;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $reference
 * @property PhoneVerificationPurpose $purpose
 * @property PhoneVerificationMethod $method
 * @property string $phone
 * @property string|null $otp_hash
 * @property string|null $claim_hash
 * @property int $attempts
 * @property Carbon $expires_at
 * @property Carbon|null $verified_at
 * @property Carbon|null $consumed_at
 * @property Carbon|null $created_at
 *
 * One attempt to prove a phone number is the caller's.
 *
 * Rows are spent, never reused: `verified_at` says the proof arrived, and
 * `consumed_at` says something (registration, login, a reset) has already been
 * allowed on the strength of it. The table doubles as the audit trail the resend
 * cooldown and daily cap read.
 */
final class PhoneVerification extends BaseModel
{
    protected $fillable = [
        'reference', 'purpose', 'method', 'phone', 'otp_hash', 'claim_hash',
        'attempts', 'expires_at', 'verified_at', 'consumed_at', 'usable_until', 'request_ip',
    ];

    /** @var list<string> */
    protected $hidden = ['otp_hash', 'claim_hash'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'purpose' => PhoneVerificationPurpose::class,
            'method' => PhoneVerificationMethod::class,
            'expires_at' => 'datetime',
            'verified_at' => 'datetime',
            'consumed_at' => 'datetime',
            'usable_until' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    /**
     * Still waiting for its proof: unspent, unexpired, unverified, guesses left.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopePending(Builder $query): Builder
    {
        return $query
            ->whereNull('verified_at')
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', (int) config('quiz.phone_verification.max_attempts'));
    }

    /**
     * Proven and not yet used, inside the window in which a proof may be spent.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeUsable(Builder $query): Builder
    {
        return $query
            ->whereNotNull('verified_at')
            ->whereNull('consumed_at')
            // A link we sent carries its own end; a proof the family made is good
            // for `spend_within_minutes` from when it was proven.
            ->where(fn (Builder $q) => $q
                ->where('usable_until', '>', now())
                ->orWhere(fn (Builder $own) => $own
                    ->whereNull('usable_until')
                    ->where('verified_at', '>', now()->subMinutes((int) config('quiz.phone_verification.spend_within_minutes')))));
    }
}
