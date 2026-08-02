<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AiProvider;
use App\Models\Concerns\HasActiveFlag;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One usable AI model - "Claude Sonnet on the office key" - registered by an
 * administrator from the panel. Which providers exist is code (AiProvider);
 * which models exist, and with whose keys, is data.
 *
 * `api_key` is encrypted at rest and never echoed back to a form. The panel
 * treats a blank key on edit as "keep the current one".
 *
 * @property string $name
 * @property AiProvider $provider
 * @property string $model_id
 * @property string $api_key
 * @property bool $is_active
 * @property bool $is_default
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property string|null $last_error
 */
final class AiModel extends BaseModel
{
    use HasActiveFlag;

    protected $fillable = [
        'name', 'provider', 'model_id', 'api_key', 'is_active', 'is_default',
    ];

    /** Never serialised - not into logs, not into a view's toArray(). */
    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return [
            'provider' => AiProvider::class,
            'api_key' => 'encrypted',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
            'last_used_at' => 'datetime',
        ];
    }

    /** @return HasMany<AiGenerationBatch, $this> */
    public function batches(): HasMany
    {
        return $this->hasMany(AiGenerationBatch::class);
    }

    /** The model pre-selected on the generate screen. */
    public static function default(): ?self
    {
        return self::query()->active()->orderByDesc('is_default')->orderBy('id')->first();
    }

    /** There is one default; setting it clears the others. */
    public function makeDefault(): void
    {
        self::query()->whereKeyNot($this->id)->update(['is_default' => false]);
        $this->forceFill(['is_default' => true])->save();
    }
}
