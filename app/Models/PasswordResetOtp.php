<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * A password-reset code sent over WhatsApp.
 *
 * Rows are never updated in place except to spend them (`consumed_at`) or to
 * count a wrong guess (`attempts`), so the table doubles as an audit trail of
 * how often a number asked for a code - which is what the resend cooldown and
 * the daily cap read.
 */
final class PasswordResetOtp extends BaseModel
{
    protected $fillable = [
        'phone',
        'otp_hash',
        'attempts',
        'expires_at',
        'consumed_at',
        'request_ip',
    ];

    /** @var list<string> */
    protected $hidden = ['otp_hash'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeForPhone(Builder $query, string $phone): Builder
    {
        return $query->where('phone', $phone);
    }

    /**
     * Codes that can still be used: unspent, unexpired, and with guesses left.
     *
     * All three conditions belong together - a caller that checks only one of
     * them re-opens the hole the other two exist to close.
     *
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query
            ->whereNull('consumed_at')
            ->where('expires_at', '>', now())
            ->where('attempts', '<', (int) config('quiz.password_reset.max_attempts'));
    }
}
