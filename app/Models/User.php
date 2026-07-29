<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Medium;
use App\Enums\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

/**
 * @property int $id
 * @property string $name
 * @property string|null $email
 * @property string|null $phone
 * @property string $password
 * @property int|null $grade_id
 * @property int|null $school_id
 * @property string|null $school_name_other
 * @property int|null $sub_district_id
 * @property int|null $district_id
 * @property int|null $state_id
 * @property int|null $exam_category_id
 * @property bool $exam_category_locked
 * @property Medium $medium_preference
 * @property UserStatus $status
 * @property string|null $gender
 * @property string|null $avatar
 * @property \Carbon\CarbonImmutable|null $dob
 * @property \Carbon\CarbonImmutable|null $last_active_at
 * @property-read StudentProfile|null $profile
 */
class User extends Authenticatable
{
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory;

    use HasRoles;
    use Notifiable;

    protected $fillable = [
        'name', 'email', 'phone', 'password',
        'grade_id', 'school_id', 'school_name_other',
        'sub_district_id', 'district_id', 'state_id',
        'exam_category_id', 'exam_category_locked',
        'medium_preference', 'dob', 'gender', 'avatar', 'status',
    ];

    /** @var list<string> */
    protected $hidden = ['password', 'remember_token'];

    /**
     * Defaults that also exist as database defaults. Declaring them here means a
     * freshly created model carries them in memory too, so observers and resources
     * never read an attribute the insert has not returned.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'exam_category_locked' => false,
        'medium_preference' => 'ml',
        'status' => 'active',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'email_verified_at' => 'datetime',
            'last_active_at' => 'datetime',
            'dob' => 'date',
            'medium_preference' => Medium::class,
            'status' => UserStatus::class,
            'exam_category_locked' => 'boolean',
        ];
    }

    /** @return HasOne<StudentProfile, $this> */
    public function profile(): HasOne
    {
        return $this->hasOne(StudentProfile::class);
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return BelongsTo<School, $this> */
    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    /** @return BelongsTo<SubDistrict, $this> */
    public function subDistrict(): BelongsTo
    {
        return $this->belongsTo(SubDistrict::class);
    }

    /** @return BelongsTo<District, $this> */
    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    /** @return BelongsTo<State, $this> */
    public function state(): BelongsTo
    {
        return $this->belongsTo(State::class);
    }

    /** @return BelongsTo<ExamCategory, $this> */
    public function examCategory(): BelongsTo
    {
        return $this->belongsTo(ExamCategory::class);
    }

    /** @return HasMany<DeviceToken, $this> */
    public function deviceTokens(): HasMany
    {
        return $this->hasMany(DeviceToken::class);
    }

    /**
     * Pivot casts are declared here because they are not inherited from the model:
     * without them earned_at arrives as a raw string.
     *
     * @return BelongsToMany<Badge, $this>
     */
    public function badges(): BelongsToMany
    {
        return $this->belongsToMany(Badge::class)
            ->withPivot(['progress', 'earned_at'])
            ->withCasts(['earned_at' => 'datetime', 'progress' => 'integer'])
            ->withTimestamps();
    }

    /** @return HasMany<RewardClaim, $this> */
    public function rewardClaims(): HasMany
    {
        return $this->hasMany(RewardClaim::class);
    }

    /**
     * The school this student attends, however it was recorded - one picked from
     * the master list, or a name they typed because theirs was not listed.
     */
    public function schoolLabel(): ?string
    {
        // Keyed off the foreign key rather than the relation: school_id is what is
        // actually nullable, and the relation must already be loaded (strict mode
        // forbids lazy loading).
        return $this->school_id !== null
            ? $this->school->name_en
            : $this->school_name_other;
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
