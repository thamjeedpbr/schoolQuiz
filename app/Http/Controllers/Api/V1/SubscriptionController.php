<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\PlanResource;
use App\Http\Resources\SubscriptionResource;
use App\Models\Plan;
use App\Models\Student;
use App\Models\StudentAccessToken;
use App\Support\CurrentStudent;
use App\Support\CurrentSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Plans and what each child is on.
 *
 * Read-only: nothing here touches money. Buying a plan is CheckoutController,
 * and the gateway's own report is RazorpayWebhookController.
 *
 * Plans are sold per exam category and held per student: an LSS child and a USS
 * child on one account are on two plans, at two prices.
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
     * With `exam_category_id`, only the plans offered to that category (its own,
     * or the general ones when it has none). Signed in as a student, their own
     * category is used when none is given. With neither, every active plan,
     * each saying which category it is for.
     *
     * @queryParam exam_category_id integer Only the plans offered to this exam category.
     *
     * @unauthenticated
     */
    public function plans(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'exam_category_id' => ['nullable', 'integer', 'exists:exam_categories,id'],
        ]);

        $categoryId = isset($validated['exam_category_id'])
            ? (int) $validated['exam_category_id']
            : $this->signedInStudent()?->exam_category_id;

        $plans = Plan::query()
            ->active()
            ->when($categoryId !== null, fn ($q) => $q->offeredTo($categoryId))
            ->with([
                'examCategory',
                'prices' => fn ($q) => $q->where('is_active', true)->orderBy('amount'),
            ])
            ->ordered()
            ->get();

        return $this->ok(PlanResource::collection($plans));
    }

    /**
     * What one child is on.
     *
     * The child the token is bound to; from an account-level token, the one
     * named by `student_id`, else the default child.
     *
     * @queryParam student_id integer A child on this account (account-level tokens only).
     */
    public function show(Request $request): JsonResponse
    {
        $student = CurrentStudent::forAccountRequest($request);

        if ($student === null) {
            return $this->ok(null, 'This account has no students yet.');
        }

        $subscription = CurrentSubscription::forStudent($student);

        if ($subscription === null) {
            // Every child starts on a trial, so this is a lapsed child - one
            // with no row for their category - and the app must be told plainly.
            return $this->ok(null, 'This student has no subscription.');
        }

        return $this->ok($this->resource($request, $subscription, $student));
    }

    /**
     * Every child on the account and the plan each is on - the family view the
     * profile switcher draws, "Ammu · LSS · trial, 5 days left".
     */
    public function index(Request $request): JsonResponse
    {
        $account = $request->user();
        $students = $account->students()
            ->with(['examCategory', 'subscriptions.plan', 'subscriptions.price', 'subscriptions.examCategory'])
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        $rows = $students->map(function (Student $student) use ($request, $account): array {
            $subscription = $student->currentSubscription();

            return [
                'student' => ['id' => $student->id, 'name' => $student->name, 'is_default' => $student->is_default],
                'exam_category' => $student->examCategory === null ? null : [
                    'id' => $student->examCategory->id,
                    'code' => $student->examCategory->code,
                    'name' => $student->examCategory->translate('name'),
                ],
                'subscription' => $subscription === null
                    ? null
                    : (new SubscriptionResource($subscription->setRelation('student', $student), $account->students()->count(), CurrentSubscription::slotsFor($account)))
                        ->toArray($request),
            ];
        })->values();

        return $this->ok($rows);
    }

    private function resource(Request $request, \App\Models\Subscription $subscription, Student $student): SubscriptionResource
    {
        $account = $request->user();

        return new SubscriptionResource(
            $subscription->loadMissing(['plan', 'price', 'examCategory'])->setRelation('student', $student),
            $account->students()->count(),
            CurrentSubscription::slotsFor($account),
        );
    }

    /**
     * The student behind a bearer token on this PUBLIC route, if one was sent.
     * The route has no auth middleware (the price list is crawlable), so the
     * Sanctum guard is asked directly.
     */
    private function signedInStudent(): ?Student
    {
        $token = Auth::guard('sanctum')->user()?->currentAccessToken();

        if (! $token instanceof StudentAccessToken || $token->student_id === null) {
            return null;
        }

        return Student::query()->find($token->student_id);
    }
}
