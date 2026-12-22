<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\SendDailyQuizReminders;
use Illuminate\Console\Command;

final class RemindDailyQuiz extends Command
{
    protected $signature = 'push:daily-quiz-reminders';

    protected $description = "Remind families whose children have not done today's daily quiz, at the time set in the panel";

    public function handle(SendDailyQuizReminders $remind): int
    {
        $this->info("{$remind()} families reminded.");

        return self::SUCCESS;
    }
}
