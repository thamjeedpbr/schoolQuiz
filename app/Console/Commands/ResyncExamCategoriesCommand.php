<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ResyncExamCategories;
use Illuminate\Console\Command;

/**
 * Re-derives every unlocked student's exam category from their class.
 *
 * The admin screen does this for the classes it touched whenever the mapping is
 * edited, so this is for the cases that bypass it: a data import, a seeder, or a
 * database somebody fixed by hand. Safe to run at any time - it writes only the
 * rows that are actually wrong, and never touches a locked student.
 */
final class ResyncExamCategoriesCommand extends Command
{
    protected $signature = 'quiz:resync-exam-categories';

    protected $description = 'Put unlocked students on the exam category their class maps to';

    public function handle(ResyncExamCategories $resync): int
    {
        $moved = $resync();

        $this->info("Moved {$moved} student(s).");

        return self::SUCCESS;
    }
}
