<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SignInMethod;
use App\Support\ClientDevice;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One sign-in to an account, and how it happened. Written by RecordSignIn.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $student_id
 * @property SignInMethod $method
 * @property string|null $device_name
 * @property array<string, mixed>|null $device
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property CarbonImmutable $created_at
 */
final class SignIn extends BaseModel
{
    use MassPrunable;

    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'student_id', 'method', 'device_name', 'device', 'ip_address', 'user_agent'];

    protected function casts(): array
    {
        return [
            'method' => SignInMethod::class,
            'device' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function clientDevice(): ClientDevice
    {
        return $this->device === null
            ? ClientDevice::guess($this->user_agent, $this->device_name)
            : ClientDevice::fromArray($this->device);
    }

    /** @return Builder<self> */
    public function prunable(): Builder
    {
        return self::query()->where('created_at', '<', now()->subDays(max(1, (int) config('quiz.sign_ins.retention_days'))));
    }
}
