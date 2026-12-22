<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasExamCategory;

/**
 * One rung of an exam category's level ladder, in XP.
 *
 * `xp_required` is what an administrator typed, and nothing else moves it. Read
 * the ladder through Services\Levels\LevelLadder, which also carries it on past
 * the last row - do not work a level out from these rows directly.
 *
 * @property int $id
 * @property int $level_number
 * @property int $xp_required
 * @property int|null $exam_category_id
 * @property array<string, mixed>|null $reward
 */
final class Level extends BaseModel
{
    use HasExamCategory;

    protected $fillable = ['exam_category_id', 'level_number', 'xp_required', 'title', 'reward', 'icon'];

    /** @var list<string> */
    protected array $translatable = ['title'];

    protected function casts(): array
    {
        return [
            'level_number' => 'integer',
            'xp_required' => 'integer',
            'reward' => 'array',
        ];
    }
}
