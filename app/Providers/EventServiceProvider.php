<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Question;
use App\Models\Student;
use App\Models\StudentAccessToken;
use App\Observers\QuestionObserver;
use App\Observers\StudentObserver;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

final class EventServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Student::observe(StudentObserver::class);

        // Auto level targets follow the number of questions pinned to a level.
        Question::observe(QuestionObserver::class);

        // Tokens carry the student they act as, so a credential issued for one
        // child can never touch another child's data.
        Sanctum::usePersonalAccessTokenModel(StudentAccessToken::class);
    }
}
