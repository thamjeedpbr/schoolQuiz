<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Question;
use App\Models\Student;
use App\Policies\QuestionPolicy;
use App\Policies\StudentPolicy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Fail loudly on lazy loading, missing attributes and silently discarded
        // fills - all of which are bugs, not conveniences.
        Model::shouldBeStrict(! $this->app->isProduction());

        Model::unguard(false);

        Date::use(\Carbon\CarbonImmutable::class);

        Gate::policy(Student::class, StudentPolicy::class);
        Gate::policy(Question::class, QuestionPolicy::class);
    }
}
