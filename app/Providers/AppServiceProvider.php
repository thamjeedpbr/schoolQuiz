<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Question;
use App\Models\Student;
use App\Policies\QuestionPolicy;
use App\Policies\StudentPolicy;
use App\Services\WhatsApp\WhatsAppManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // WhatsApp sending. Which provider actually sends is config('whatsapp.default'),
        // so swapping providers is an env change, not a code change. Every call site
        // goes through the App\Facades\WhatsApp facade, which resolves this.
        $this->app->singleton(WhatsAppManager::class, fn ($app) => new WhatsAppManager($app));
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
