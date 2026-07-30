<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\PlanResource;
use App\Http\Resources\SubscriptionResource;
use App\Models\Plan;
use App\Support\CurrentSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Plans and what this account is on.
 *
 * Taking money is S2 - there is deliberately no checkout here yet. Everything
 * below works, and works without a payment gateway existing, which is why the
 * milestone was split there.
 *
 * @group Subscription
 */
final class SubscriptionController extends BaseController
{
    /**
     * The price list.
     *
     * Public, because the pricing page has to be crawlable and is the first
     * question every parent asks.
     *
     * @unauthenticated
     */
    public function plans(): JsonResponse
    {
        $plans = Plan::query()
            ->active()
            ->with(['prices' => fn ($q) => $q->where('is_active', true)->orderBy('amount')])
            ->ordered()
            ->get();

        return $this->ok(PlanResource::collection($plans));
    }

    /** What this account is on, and how many child slots it has left. */
    public function show(Request $request): JsonResponse
    {
        $account = $request->user();
        $subscription = CurrentSubscription::forAccount($account);

        if ($subscription === null) {
            // Should not happen - registration starts a trial and a migration
            // backfilled the rest - but an account with no row is lapsed, not
            // unlimited, and the app needs to be told that plainly.
            return $this->ok(null, 'This account has no subscription.');
        }

        return $this->ok(new SubscriptionResource(
            $subscription->load(['plan', 'price']),
            $account->students()->count(),
        ));
    }
}
