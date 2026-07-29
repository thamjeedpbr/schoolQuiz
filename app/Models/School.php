<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasActiveFlag;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The school master list. district_id and state_id are denormalised from the
 * sub-district so ranking never has to join up the geography chain.
 */
final class School extends BaseModel
{
    use HasActiveFlag;

    protected $fillable = [
        'code', 'name_en', 'name_ml',
        'sub_district_id', 'district_id', 'state_id',
        'address_line', 'place', 'post_office', 'pincode',
        'category', 'management', 'medium', 'phone', 'email', 'is_active',
    ];

    /**
     * What the registration dropdown may narrow by. `search` runs the scope
     * below; anything not listed here is rejected rather than ignored.
     *
     * @var array{filters?: list<string>, sorts?: list<string>, includes?: list<string>, default_sort?: string}
     */
    protected array $filterable = [
        'filters' => ['scope:search', 'district_id', 'sub_district_id', 'state_id', 'category', 'management'],
        'sorts' => ['name_en', 'name_ml', 'code'],
        'includes' => ['district', 'subDistrict', 'state'],
        'default_sort' => 'name_en',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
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

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /**
     * The registration dropdown search: matches the English name, the Malayalam
     * name, or the official school code.
     *
     * FULLTEXT handles the names; a short term falls back to LIKE because FULLTEXT
     * ignores words below the server's minimum token length.
     *
     * @param  Builder<School>  $query
     * @return Builder<School>
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $term = trim($term);

        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $q) use ($term): void {
            $q->where('code', $term)
                ->orWhere('code', 'like', "{$term}%")
                ->orWhere('name_en', 'like', "%{$term}%")
                ->orWhere('name_ml', 'like', "%{$term}%");

            if (mb_strlen($term) >= 4) {
                $q->orWhereFullText(['name_en', 'name_ml'], $term);
            }
        });
    }

    /** "Name (CODE)" - what the dropdown shows when two schools share a name. */
    public function displayName(): string
    {
        return "{$this->name_en} ({$this->code})";
    }
}
