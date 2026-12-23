<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A sign-up whose details are in but whose phone number is not proven yet.
 *
 * Written by StartRegistration, turned into an account by CompleteRegistration.
 * The details are encrypted, hold the password only as a hash, and are wiped the
 * moment the account exists.
 *
 * @property int $id
 * @property string $registration_id
 * @property int $phone_verification_id
 * @property string $phone
 * @property array<string, mixed>|null $details
 * @property int|null $user_id
 * @property Carbon|null $completed_at
 * @property Carbon|null $created_at
 * @property-read User|null $account
 */
final class PendingRegistration extends BaseModel
{
    use MassPrunable;

    protected $fillable = ['registration_id', 'phone_verification_id', 'phone', 'details', 'user_id', 'completed_at'];

    /** @var list<string> */
    protected $hidden = ['details'];

    /** @return array<string, mixed> */
    protected function casts(): array
    {
        return [
            'details' => 'encrypted:array',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PhoneVerification, $this> */
    public function verification(): BelongsTo
    {
        return $this->belongsTo(PhoneVerification::class, 'phone_verification_id');
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('created_at', '<', now()->subDay());
    }
}
