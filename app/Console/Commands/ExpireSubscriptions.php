<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Marks subscriptions whose window has closed.
 *
 * Entitlement never depended on this - `Subscription::isEntitled()` checks the
 * date, so a family loses access the moment their window closes whether or not
 * this has run. What it fixes is what the row SAYS: without it a trial that ran
 * out a fortnight ago still reports `trialing`, the app puts a red chip reading
 * "Free trial" beside the words "your plan has ended", and the admin panel's
 * status filter cannot find the accounts that need chasing.
 *
 * Cancelled stays cancelled: it means "will not renew", and the family keeps
 * everything until the date they paid for. Only the date decides expiry.
 */
final class ExpireSubscriptions extends Command
{
    protected $signature = 'subscriptions:expire';

    protected $description = 'Mark subscriptions past their end date as expired';

    public function handle(): int
    {
        $count = Subscription::query()
            ->whereIn('status', [
                SubscriptionStatus::Trialing->value,
                SubscriptionStatus::Active->value,
                SubscriptionStatus::PastDue->value,
                SubscriptionStatus::Cancelled->value,
            ])
            ->where('ends_at', '<', CarbonImmutable::now())
            ->update(['status' => SubscriptionStatus::Expired->value]);

        $this->info("Expired {$count} subscription(s).");

        return self::SUCCESS;
    }
}
