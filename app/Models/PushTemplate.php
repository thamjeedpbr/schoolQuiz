<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\PushDestination;
use App\Enums\PushMoment;
use App\Models\Concerns\HasActiveFlag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * A saved message for System -> Push notifications: wording in both languages
 * and the screen a tap opens. It only fills in a notification being written, so
 * changing one never changes a notification already scheduled or sent.
 *
 * @property int $id
 * @property string|null $key which starter template this began as; null for one written here
 * @property PushMoment $moment
 * @property array<string, string> $title
 * @property array<string, string> $body
 * @property PushDestination $destination
 * @property bool $is_active
 * @property int|null $updated_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class PushTemplate extends BaseModel
{
    use HasActiveFlag;

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'moment' => PushMoment::class,
            'title' => 'array',
            'body' => 'array',
            'destination' => PushDestination::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * In the order the moments are listed, oldest first within one.
     *
     * @param  Builder<PushTemplate>  $query
     * @return Builder<PushTemplate>
     */
    public function scopeByMoment(Builder $query): Builder
    {
        $moments = PushMoment::values();

        return $query
            ->orderByRaw('FIELD(moment, '.implode(',', array_fill(0, count($moments), '?')).')', $moments)
            ->orderBy('id');
    }

    /**
     * What the notification form is filled in with.
     *
     * @return array{title_en: string, title_ml: string, body_en: string, body_ml: string, destination: string}
     */
    public function fields(): array
    {
        return [
            'title_en' => $this->title['en'] ?? '',
            'title_ml' => $this->title['ml'] ?? '',
            'body_en' => $this->body['en'] ?? '',
            'body_ml' => $this->body['ml'] ?? '',
            'destination' => $this->destination->value,
        ];
    }
}
