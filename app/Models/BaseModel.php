<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasTranslations;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Shared base for the domain models. Carries HasTranslations so any model can
 * declare $translatable, and keeps model-level conventions in one place.
 */
abstract class BaseModel extends Model
{
    /** @use HasFactory<Factory> */
    use HasFactory;

    use HasTranslations;

    /**
     * Filters, sorts and includes allowed on list endpoints. Anything not listed
     * here is rejected rather than silently ignored.
     *
     * Read by Support\Http\BuildsListQueries. A filter name may carry a kind:
     * `scope:search`, `partial:name_en`; plain names are exact matches.
     *
     * @var array{filters?: list<string>, sorts?: list<string>, includes?: list<string>, default_sort?: string}
     */
    protected array $filterable = [];

    /** @return array{filters: list<string>, sorts: list<string>, includes: list<string>, default_sort: string|null} */
    public function filterable(): array
    {
        return [
            'filters' => $this->filterable['filters'] ?? [],
            'sorts' => $this->filterable['sorts'] ?? [],
            'includes' => $this->filterable['includes'] ?? [],
            'default_sort' => $this->filterable['default_sort'] ?? null,
        ];
    }
}
