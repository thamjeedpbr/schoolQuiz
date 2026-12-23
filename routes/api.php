<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\AppConfigController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\BannerController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\CheckoutController;
use App\Http\Controllers\Api\V1\DailyQuizController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\FeedController;
use App\Http\Controllers\Api\V1\LeaderboardController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PingController;
use App\Http\Controllers\Api\V1\ProgressController;
use App\Http\Controllers\Api\V1\QuestionGroupController;
use App\Http\Controllers\Api\V1\Auth\PhoneVerificationController;
use App\Http\Controllers\Api\V1\Auth\RegistrationController;
use App\Http\Controllers\Api\V1\QuikpairWebhookController;
use App\Http\Controllers\Api\V1\RazorpayWebhookController;
use App\Http\Controllers\Api\V1\RewardController;
use App\Http\Controllers\Api\V1\StudentController;
use App\Http\Controllers\Api\V1\SubscriptionController;
use App\Http\Controllers\Api\V1\SupportController;
use App\Http\Controllers\Api\V1\TutorialController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
| Grouped by middleware stack so route files stay declarative:
|
|   public   - unauthenticated (auth, catalog lookups, school dropdown)
|   student  - auth:sanctum + role:student
|   admin    - auth:sanctum + role:admin|content_editor, prefixed /admin
*/

Route::prefix('v1')->name('api.v1.')->group(function (): void {

    Route::get('ping', PingController::class)->name('ping');

    /*
    |----------------------------------------------------------------------
    | Public
    |----------------------------------------------------------------------
    */
    Route::middleware('throttle:auth')->group(function (): void {
        Route::post('auth/register', [AuthController::class, 'register'])->name('auth.register');
        // Sign-up with phone verification on: save the form, prove the number, finish.
        Route::post('auth/register/start', [RegistrationController::class, 'start'])->name('auth.register.start');
        Route::post('auth/register/finish', [RegistrationController::class, 'finish'])->name('auth.register.finish');
        Route::post('auth/login', [AuthController::class, 'login'])->name('auth.login');

        // Both sit behind the auth limiter: forgot-password sends mail, and
        // reset-password accepts a short numeric code worth guessing at.
        Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword'])
            ->name('auth.forgot-password');
        Route::post('auth/reset-password', [AuthController::class, 'resetPassword'])
            ->name('auth.reset-password');

        // Phone verification (method chosen under System -> Settings).
        Route::post('auth/phone/start', [PhoneVerificationController::class, 'start'])
            ->name('auth.phone.start');
        Route::post('auth/phone/verify', [PhoneVerificationController::class, 'verify'])
            ->name('auth.phone.verify');
        Route::post('auth/phone/login', [PhoneVerificationController::class, 'login'])
            ->name('auth.phone.login');
    });

    Route::post('auth/register/check', [RegistrationController::class, 'check'])
        ->middleware('throttle:phone-check')->name('auth.register.check');

    // Polled every couple of seconds while the student is in WhatsApp, so it sits
    // behind the generous public limiter, not the 10-a-minute auth one.
    Route::middleware('throttle:public')->group(function (): void {
        Route::get('auth/phone-method', [PhoneVerificationController::class, 'method'])
            ->name('auth.phone.method');
        Route::get('auth/phone/{reference}', [PhoneVerificationController::class, 'status'])
            ->where('reference', '[A-Za-z0-9]{48}')->name('auth.phone.status');
    });

    // Quikpair's report of an inbound WhatsApp message. Signature-checked, and
    // deliberately not IP-throttled, like the Razorpay webhook above.
    Route::post('webhooks/quikpair', [QuikpairWebhookController::class, 'handle'])
        ->name('webhooks.quikpair');

    // The price list is public: a parent asks what it costs before anything else,
    // and the pricing page has to be crawlable.
    Route::get('plans', [SubscriptionController::class, 'plans'])
        ->middleware('throttle:public')->name('plans.index');

    /*
     * Razorpay's own report of what happened, and the source of truth for every
     * payment.
     *
     * Unauthenticated by necessity - the caller is a gateway, not a family - and
     * authenticated in fact by the signature on the raw body, which the
     * controller checks before it reads anything else. Not throttled by IP:
     * Razorpay retries a failed delivery for hours, and a 429 would look to them
     * like an outage worth retrying harder.
     */
    Route::post('webhooks/razorpay', [RazorpayWebhookController::class, 'handle'])
        ->name('webhooks.razorpay');

    // Home-screen banners. Public because none of it is student-specific - the
    // app can draw the home screen's furniture before the child's own data lands.
    Route::get('banners', [BannerController::class, 'index'])
        ->middleware('throttle:public')->name('banners.index');

    // What an administrator has set for the installed app - which screens block
    // screenshots. Public: the app needs it before anyone has signed in.
    Route::get('app-config', AppConfigController::class)
        ->middleware('throttle:public')->name('app-config');

    // How the app works, in both languages. Public: it is help, not data.
    Route::get('tutorial', [TutorialController::class, 'index'])
        ->middleware('throttle:public')->name('tutorial.index');

    Route::middleware('throttle:public')->prefix('catalog')->name('catalog.')->group(function (): void {
        Route::get('grades', [CatalogController::class, 'grades'])->name('grades');
        Route::get('mediums', [CatalogController::class, 'mediums'])->name('mediums');
        Route::get('exam-categories', [CatalogController::class, 'examCategories'])->name('exam-categories');
        Route::get('states', [CatalogController::class, 'states'])->name('states');
        Route::get('districts', [CatalogController::class, 'districts'])->name('districts');
        Route::get('sub-districts', [CatalogController::class, 'subDistricts'])->name('sub-districts');
        Route::get('schools', [CatalogController::class, 'schools'])->name('schools');
    });

    /*
    |----------------------------------------------------------------------
    | Authenticated
    |----------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', 'remember.device', 'throttle:api'])->group(function (): void {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::patch('auth/me', [AuthController::class, 'updateMe'])->name('auth.me.update');

        // Student-specific: it narrows to the current student's class and renders
        // in their medium, so it cannot be a public lookup.
        Route::get('catalog/subjects', [CatalogController::class, 'subjects'])->name('catalog.subjects');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        /*
        |------------------------------------------------------------------
        | Students on this account
        |------------------------------------------------------------------
        | Account-level: these work with any token, because they are how the
        | app discovers and switches between children.
        */
        Route::get('students', [StudentController::class, 'index'])->name('students.index');
        Route::post('students', [StudentController::class, 'store'])->name('students.store');
        Route::get('students/{student}', [StudentController::class, 'show'])->name('students.show');
        Route::patch('students/{student}', [StudentController::class, 'update'])->name('students.update');
        Route::delete('students/{student}', [StudentController::class, 'destroy'])->name('students.destroy');
        // Switching child = getting a token bound to them.
        Route::post('students/{student}/token', [StudentController::class, 'token'])->name('students.token');
        Route::post('students/{student}/default', [StudentController::class, 'makeDefault'])->name('students.default');

        /*
        |------------------------------------------------------------------
        | Devices and the inbox
        |------------------------------------------------------------------
        | Both belong to the account, not to a child: one tablet shared by
        | three siblings is one device with one inbox.
        */
        Route::post('devices', [DeviceController::class, 'store'])->name('devices.store');
        Route::delete('devices', [DeviceController::class, 'destroy'])->name('devices.destroy');

        // What one child is on - each child carries their own plan (a
        // `student_id` picks one from an account-level token).
        Route::get('subscription', [SubscriptionController::class, 'show'])->name('subscription.show');
        // Every child on the account with the plan each is on.
        Route::get('subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');

        /*
         * Buying. Two steps because a hosted checkout is two steps: we reserve
         * an order, their browser pays Razorpay directly, their browser reports
         * back. The report is signature-checked here, but the webhook below is
         * the source of truth - both run the same idempotent ApplyPayment.
         *
         * Throttled hard. Each call to `checkout` writes a payment row and
         * reserves an order with the gateway.
         */
        Route::post('subscription/checkout', [CheckoutController::class, 'store'])
            ->middleware('throttle:6,1')->name('subscription.checkout');
        Route::post('subscription/confirm', [CheckoutController::class, 'confirm'])
            ->middleware('throttle:20,1')->name('subscription.confirm');
        Route::get('subscription/payments', [CheckoutController::class, 'payments'])
            ->name('subscription.payments');

        Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('notifications/unread-count', [NotificationController::class, 'unreadCount'])
            ->name('notifications.unread-count');
        Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])
            ->name('notifications.read-all');
        Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])
            ->name('notifications.read');
    });

    /*
    |----------------------------------------------------------------------
    | Student
    |----------------------------------------------------------------------
    */
    // `profile.complete` refuses an older account still missing its WhatsApp
    // number, gender or school - but only while the admin switch is on. The help
    // desk below opts out: a family stuck on that screen must still reach us.
    Route::middleware(['auth:sanctum', 'remember.device', 'role:student', 'throttle:api', 'profile.complete'])->group(function (): void {
        // The two hot paths get their own budgets.
        Route::get('feed/next', [FeedController::class, 'next'])
            ->middleware('throttle:feed')->name('feed.next');
        Route::get('feed/timed-options', [FeedController::class, 'timedOptions'])->name('feed.timed-options');
        Route::post('answers', [FeedController::class, 'answer'])
            ->middleware('throttle:answers')->name('answers.store');

        Route::get('me/review', [FeedController::class, 'review'])
            ->middleware('feature:review')->name('me.review');
        Route::get('me/fix-it', [FeedController::class, 'fixIt'])
            ->middleware('feature:review')->name('me.fix-it');

        // The daily quiz - one fixed set a day per class, each question answered
        // once, right answers worth double. See docs/daily-quiz.md.
        Route::get('daily-quiz', [DailyQuizController::class, 'show'])
            ->middleware(['throttle:feed', 'feature:daily_quiz'])->name('daily-quiz.show');
        Route::post('daily-quiz/answers', [DailyQuizController::class, 'answer'])
            ->middleware(['throttle:answers', 'feature:daily_quiz'])->name('daily-quiz.answers.store');

        // Curated sets - a passage or a video, then its questions. Answering them
        // goes through POST /answers like anything else; these two endpoints only
        // decide which questions are asked and what is shown above them.
        Route::get('question-groups', [QuestionGroupController::class, 'index'])
            ->name('question-groups.index');
        Route::get('question-groups/{questionGroup}', [QuestionGroupController::class, 'show'])
            ->name('question-groups.show');
        // One special day's own board - not one of the seven, see GroupLeaderboard.
        Route::get('question-groups/{questionGroup}/leaderboard', [QuestionGroupController::class, 'leaderboard'])
            ->middleware('feature:leaderboards')->name('question-groups.leaderboard');

        // Each route below is one feature a plan can include or leave out - see
        // App\Enums\Feature. The feed and the question groups are several
        // features behind one URL, so they check in their controllers.
        Route::get('me/progress', [ProgressController::class, 'progress'])
            ->middleware('feature:progress_stats')->name('me.progress');
        // The whole level ladder plus where this child stands on it - the journey map.
        Route::get('me/journey', [ProgressController::class, 'journey'])
            ->middleware('feature:journey')->name('me.journey');
        Route::get('me/stats', [ProgressController::class, 'stats'])
            ->middleware('feature:progress_stats')->name('me.stats');
        Route::get('me/badges', [ProgressController::class, 'badges'])
            ->middleware('feature:badges')->name('me.badges');

        Route::get('rewards', [RewardController::class, 'index'])
            ->middleware('feature:daily_reward')->name('rewards.index');
        Route::post('rewards/daily/claim', [RewardController::class, 'claimDaily'])
            ->middleware('feature:daily_reward')->name('rewards.daily.claim');

        Route::get('leaderboards', [LeaderboardController::class, 'index'])
            ->middleware('feature:leaderboards')->name('leaderboards.index');
        Route::get('toppers', [LeaderboardController::class, 'toppers'])
            ->middleware('feature:toppers')->name('toppers.index');
        Route::get('me/rank', [LeaderboardController::class, 'myRank'])
            ->middleware('feature:leaderboards')->name('me.rank');
        // Every live board this child is in the top 10 of - the home screen's topper
        // banner and certificate. Best (widest scope, longest period) first.
        Route::get('me/top-ranks', [LeaderboardController::class, 'topRanks'])
            ->middleware('feature:leaderboards')->name('me.top-ranks');
        // The child's own place on one board as a certificate - the leaderboard
        // screen's button. Null title below the admin's rank limit or off the board.
        Route::get('me/certificate', [LeaderboardController::class, 'certificate'])
            ->middleware('feature:leaderboards')->name('me.certificate');

        // The help desk - a conversation with an administrator, screenshots
        // included. Not a plan feature: anyone can report a wrong question.
        // See docs/help-desk.md.
        Route::withoutMiddleware('profile.complete')->group(function (): void {
        Route::get('support/tickets', [SupportController::class, 'index'])->name('support.tickets.index');
        Route::get('support/unread-count', [SupportController::class, 'unreadCount'])->name('support.unread-count');
        Route::post('support/tickets', [SupportController::class, 'store'])
            ->middleware('throttle:support')->name('support.tickets.store');
        Route::get('support/tickets/{ticket}', [SupportController::class, 'show'])
            ->whereNumber('ticket')->name('support.tickets.show');
        Route::post('support/tickets/{ticket}/messages', [SupportController::class, 'reply'])
            ->whereNumber('ticket')->middleware('throttle:support')->name('support.tickets.reply');
        });
    });

    // Administration is not part of this API - it is a Blade panel served under
    // /admin by routes/web.php, using session auth rather than tokens.
});
