<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * An account - the thing that logs in.
 *
 * An account is NOT a student. One login holds one or more students (a parent with
 * several children, or an older student with just themselves), and every piece of
 * learning data - class, school, answers, points, rankings - hangs off the student,
 * never off this row.
 *
 * Administrators are accounts too; they simply have no students.
 *
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property string|null $phone
 * @property string $password
 * @property UserStatus $status
 * @property \Carbon\CarbonImmutable|null $last_active_at
 */
class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use Notifiable;

    protected $fillable = ['name', 'email', 'phone', 'password', 'status'];

    /** @var list<string> */
    protected $hidden = ['password', 'remember_token'];

    /** @var array<string, mixed> */
    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'email_verified_at' => 'datetime',
            'last_active_at' => 'datetime',
            'status' => UserStatus::class,
        ];
    }

    /** The children studying under this account. */
    /** @return HasMany<Student, $this> */
    public function students(): HasMany
    {
        return $this->hasMany(Student::class);
    }

    /**
     * What this account is entitled to. One per account - the newest row wins if
     * history has left more than one behind.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne<Subscription, $this>
     */
    public function subscription(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(Subscription::class)->latestOfMany();
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<DeviceToken, $this> */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /**
     * The student the app opens on.
     *
     * Loads the display relations, because every caller serialises the result
     * straight into a response. StudentResource renders them with whenLoaded, so
     * an unloaded student comes back missing its class, school and exam category -
     * a half-populated payload that looks like a student with no class set.
     */
    public function defaultStudent(): ?Student
    {
        return $this->students()
            ->with(['grade', 'school', 'examCategory'])
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    /** Login accepts either an email address or a phone number. */
    public static function findByLogin(string $login): ?self
    {
        $digits = preg_replace('/\D+/', '', $login) ?? '';

        return self::query()
            ->where('email', mb_strtolower($login))
            ->when($digits !== '', fn ($q) => $q->orWhere('phone', $digits))
            ->first();
    }
}
