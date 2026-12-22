<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\LeaderboardRefreshGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The last rebuild of one group of leaderboards. Written only by
 * Services\Ranking\LeaderboardRefresher.
 *
 * @property LeaderboardRefreshGroup $group
 * @property Carbon|null $built_at
 * @property Carbon|null $requested_at
 * @property int $boards
 * @property int $rows
 * @property int $duration_ms
 */
final class LeaderboardRefresh extends Model
{
    protected $primaryKey = 'group';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['group', 'built_at', 'requested_at', 'boards', 'rows', 'duration_ms'];

    protected function casts(): array
    {
        return [
            'group' => LeaderboardRefreshGroup::class,
            'built_at' => 'datetime',
            'requested_at' => 'datetime',
            'boards' => 'integer',
            'rows' => 'integer',
            'duration_ms' => 'integer',
        ];
    }
}
