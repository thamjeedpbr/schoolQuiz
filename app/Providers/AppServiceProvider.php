<?php

declare(strict_types=1);

namespace App\Providers;

use App\Actions\RecalculateLevelCurve;
use App\Contracts\PaymentGateway;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Policies\QuestionPolicy;
use App\Policies\StudentPolicy;
use App\Services\Payments\FakeGateway;
use App\Services\Payments\GatewayResolver;
use App\Services\WhatsApp\WhatsAppManager;
use App\Support\DefaultExamCategory;
use App\Support\SiteRebuild;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped so its "already queued" flag resets per request and per job.
        $this->app->scoped(RecalculateLevelCurve::class);
        $this->app->scoped(SiteRebuild::class);

        // Per request and per job, never per process: see the class.
        $this->app->scoped(DefaultExamCategory::class);

        // WhatsApp sending. Which provider actually sends is config('whatsapp.default'),
        // so swapping providers is an env change, not a code change. Every call site
        // goes through the App\Facades\WhatsApp facade, which resolves this.
        $this->app->singleton(WhatsAppManager::class, fn ($app) => new WhatsAppManager($app));

        /*
         * Taking money. GatewayResolver picks Razorpay when it is configured,
         * the fake gateway only on local/testing, and otherwise switches online
         * payment off - never the fake, whose signing secret is in the source.
         */
        $this->app->singleton(PaymentGateway::class, function (): PaymentGateway {
            /*
             * Tests NEVER reach a gateway.
             *
             * Not a convenience - a correctness rule. A developer with real
             * credentials in their .env would otherwise have the suite create
             * live orders against Razorpay, which is slow, needs the network,
             * and on production keys is somebody's money. The fake signs with a
             * fixed secret, so the signature checks are still real checks.
             */
            if ($this->app->runningUnitTests()) {
                return new FakeGateway;
            }

            return GatewayResolver::resolve(
                (string) $this->app->environment(),
                config('services.razorpay.key'),
                config('services.razorpay.secret'),
                config('services.razorpay.webhook_secret'),
            );
        });
    }

    public function boot(): void
    {
        // Fail loudly on lazy loading, missing attributes and silently discarded
        // fills - all of which are bugs, not conveniences.
        Model::shouldBeStrict(! $this->app->isProduction());

        Model::unguard(false);

        Date::use(CarbonImmutable::class);

        Gate::policy(Student::class, StudentPolicy::class);
        Gate::policy(Question::class, QuestionPolicy::class);

        // System -> Settings: switches that change what every student sees.
        Gate::define('manage-settings', fn (User $user): bool => $user->hasAnyRole(['super_admin', 'admin']));
    }
}
