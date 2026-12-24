<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AiGenerationController;
use App\Http\Controllers\Admin\AiModelController;
use App\Http\Controllers\Admin\AuthController;
use App\Http\Controllers\Admin\BadgeController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\DailyQuizController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DistrictController;
use App\Http\Controllers\Admin\ExamCategoryController;
use App\Http\Controllers\Admin\GradeController;
use App\Http\Controllers\Admin\LevelController;
use App\Http\Controllers\Admin\McpConnectionController;
use App\Http\Controllers\Admin\MigrateController;
use App\Http\Controllers\Admin\PlanController;
use App\Http\Controllers\Admin\PlanPriceController;
use App\Http\Controllers\Admin\PushNotificationController;
use App\Http\Controllers\Admin\PushTemplateController;
use App\Http\Controllers\Admin\QuestionController;
use App\Http\Controllers\Admin\QuestionGroupController;
use App\Http\Controllers\Admin\QuestionImportController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\RewardController;
use App\Http\Controllers\Admin\SchoolController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\StateController;
use App\Http\Controllers\Admin\StorageConnectionController;
use App\Http\Controllers\Admin\SubDistrictController;
use App\Http\Controllers\Admin\SubjectController;
use App\Http\Controllers\Admin\SubscriptionController as AdminSubscriptionController;
use App\Http\Controllers\Admin\SupportTicketController;
use App\Http\Controllers\Admin\TopicController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\WhatsAppConnectionController;
use App\Http\Controllers\Admin\WorkingCategoryController;
use App\Http\Controllers\SupportAttachmentController;
use App\Models\AiModel;
use App\Models\Badge;
use App\Models\Banner;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Reward;
use App\Models\School;
use App\Models\State;
use App\Models\Student;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\Topic;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Admin panel
|--------------------------------------------------------------------------
| Server-rendered Blade with session auth. Entirely separate from the student
| API in routes/api.php, which uses Sanctum tokens and never touches these
| routes.
*/

// Help desk screenshots, private and served only through signed, expiring
// links - see SupportAttachmentController.
Route::get('support/attachments/{media}', SupportAttachmentController::class)
    ->middleware('signed')->name('support.attachments.show');

Route::redirect('/', '/admin');

Route::prefix('admin')->name('admin.')->group(function (): void {

    Route::middleware('guest')->group(function (): void {
        Route::get('login', [AuthController::class, 'showLogin'])->name('login');
        Route::post('login', [AuthController::class, 'login'])
            ->middleware('throttle:10,1')
            ->name('login.attempt');
    });

    Route::post('logout', [AuthController::class, 'logout'])
        ->middleware('auth')
        ->name('logout');

    Route::middleware(['auth', 'admin'])->group(function (): void {
        Route::get('/', DashboardController::class)->name('dashboard');

        // The exam category every scoped screen shows (the sidebar dropdown).
        Route::post('working-category', WorkingCategoryController::class)->name('working-category');

        /*
        | Questions - the only screen with a workflow beyond plain CRUD.
        */
        // Before the resource, so `questions/import` never collides with the
        // `questions/{question}` parameter routes.
        Route::get('questions/import', [QuestionImportController::class, 'form'])
            ->name('questions.import.form');
        Route::post('questions/import', [QuestionImportController::class, 'store'])
            ->name('questions.import.store');
        Route::get('questions/import/template', [QuestionImportController::class, 'template'])
            ->name('questions.import.template');
        Route::get('questions/import/prompt', [QuestionImportController::class, 'prompt'])
            ->name('questions.import.prompt');

        Route::get('questions/bulk', [QuestionController::class, 'bulkCreate'])
            ->name('questions.bulk');
        Route::post('questions/bulk', [QuestionController::class, 'bulkStore'])
            ->name('questions.bulk.store');

        Route::resource('questions', QuestionController::class)->except('show');
        // One route for the row buttons and the bulk bar - see updateStatus.
        Route::post('questions/status', [QuestionController::class, 'updateStatus'])
            ->name('questions.status');

        // "Edit selected…" - class, level, subject and the rest for every ticked row.
        Route::post('questions/bulk-update', [QuestionController::class, 'bulkUpdate'])
            ->name('questions.update.bulk');
        Route::post('questions/archive', [QuestionController::class, 'bulkArchive'])
            ->name('questions.archive.bulk');

        Route::post('questions/verify', [QuestionController::class, 'bulkVerify'])
            ->name('questions.verify.bulk');
        // Permanent - only for a question nobody has used (see the policy).
        // POST, not DELETE: `DELETE questions/{question}` is the resource's archive.
        Route::post('questions/delete', [QuestionController::class, 'bulkForceDestroy'])
            ->name('questions.force-destroy.bulk');
        Route::delete('questions/{question}/permanent', [QuestionController::class, 'forceDestroy'])
            ->name('questions.force-destroy');
        Route::post('questions/{question}/verify', [QuestionController::class, 'verify'])
            ->name('questions.verify');
        Route::post('questions/{question}/explanation', [QuestionController::class, 'toggleExplanation'])
            ->name('questions.explanation.toggle');
        // The expanded row: options and the correct answer, fetched on demand.
        Route::get('questions/{question}/details', [QuestionController::class, 'details'])
            ->name('questions.details');
        Route::post('questions/{question}/activate', [QuestionController::class, 'activate'])
            ->name('questions.activate');
        Route::post('questions/{question}/deactivate', [QuestionController::class, 'deactivate'])
            ->name('questions.deactivate');
        Route::post('questions/{question}/link-translation', [QuestionController::class, 'linkTranslation'])
            ->name('questions.link-translation');
        Route::post('questions/{question}/unlink-translation', [QuestionController::class, 'unlinkTranslation'])
            ->name('questions.unlink-translation');
        Route::delete('questions/{question}/image', [QuestionController::class, 'deleteImage'])
            ->name('questions.image.destroy');

        /*
        | AI generation. Generating drafts is open to anyone who may create
        | questions (checked in the controller); the model registry - and the
        | API keys in it - is admin only.
        */
        Route::prefix('ai')->name('ai.')->group(function (): void {
            Route::get('generate', [AiGenerationController::class, 'form'])->name('generate');
            Route::post('generate', [AiGenerationController::class, 'store'])->name('generate.store');
            Route::get('batches', [AiGenerationController::class, 'index'])->name('batches.index');
            Route::get('batches/{batch}', [AiGenerationController::class, 'show'])->name('batches.show');
            Route::get('batches/{batch}/status', [AiGenerationController::class, 'status'])->name('batches.status');
            Route::post('batches/{batch}/confirm', [AiGenerationController::class, 'confirm'])->name('batches.confirm');
            Route::delete('batches/{batch}', [AiGenerationController::class, 'destroy'])->name('batches.destroy');
        });

        Route::middleware('can:viewAny,'.AiModel::class)->group(function (): void {
            Route::resource('ai-models', AiModelController::class)->except('show');
            Route::post('ai-models/{ai_model}/test', [AiModelController::class, 'test'])->name('ai-models.test');
        });

        /*
         * Curated sets of questions. The extra routes are the attach/reorder side
         * of the edit screen - a group draws from the whole bank, so choosing its
         * questions is a search, not a field on the form.
         */
        Route::resource('question-groups', QuestionGroupController::class)->except('show');
        Route::post('question-groups/{questionGroup}/questions', [QuestionGroupController::class, 'attachQuestions'])
            ->name('question-groups.questions.attach');
        Route::delete('question-groups/{questionGroup}/questions', [QuestionGroupController::class, 'detachQuestion'])
            ->name('question-groups.questions.detach');
        Route::post('question-groups/{questionGroup}/reorder', [QuestionGroupController::class, 'reorderQuestions'])
            ->name('question-groups.questions.reorder');
        // Publish, unpublish, verify or un-verify, one row or every ticked one.
        Route::post('question-groups/{questionGroup}/questions/review', [QuestionGroupController::class, 'reviewQuestions'])
            ->name('question-groups.questions.review');
        Route::post('question-groups/{questionGroup}/questions/{question}/general', [QuestionGroupController::class, 'toggleGeneral'])
            ->name('question-groups.questions.general');
        Route::delete('question-groups/{questionGroup}/icon', [QuestionGroupController::class, 'deleteIcon'])
            ->name('question-groups.icon.destroy');
        Route::delete('question-groups/{questionGroup}/photos/{media}', [QuestionGroupController::class, 'deletePhoto'])
            ->whereNumber('media')
            ->name('question-groups.photos.destroy');

        // What the daily quiz is built from, for the working category. It reaches
        // every student in it, so changing it is an administrator's.
        Route::get('daily-quiz', [DailyQuizController::class, 'index'])->name('daily-quiz.index');
        Route::put('daily-quiz', [DailyQuizController::class, 'update'])
            ->middleware('can:manage-records,'.ExamCategory::class)->name('daily-quiz.update');

        /*
        | Everything below is the same screen with different columns, which is why
        | they all share CrudController.
        |
        | Every panel user may read the listings (Selling aside). Who may change a record - and so
        | open its form - is AdminPolicy's list, looked up by model.
        */
        $writes = ['create', 'store', 'edit', 'update', 'destroy'];
        $manages = fn (string $model): string => "can:manage-records,{$model}";

        Route::resource('grades', GradeController::class)->except('show')
            ->middlewareFor($writes, $manages(Grade::class));
        Route::resource('subjects', SubjectController::class)->except('show')
            ->middlewareFor($writes, $manages(Subject::class));
        // The icon is media-library-backed, hence the extra delete route - the
        // same shape as the banner illustration below.
        Route::delete('subjects/{subject}/icon', [SubjectController::class, 'deleteIcon'])
            ->middleware($manages(Subject::class))->name('subjects.icon.destroy');
        Route::resource('topics', TopicController::class)->except('show')
            ->middlewareFor($writes, $manages(Topic::class));
        Route::resource('exam-categories', ExamCategoryController::class)->except('show')
            ->middlewareFor($writes, $manages(ExamCategory::class));
        Route::resource('schools', SchoolController::class)->except('show')
            ->middlewareFor($writes, $manages(School::class));
        Route::resource('states', StateController::class)->except('show')
            ->middlewareFor($writes, $manages(State::class));
        Route::resource('districts', DistrictController::class)->except('show')
            ->middlewareFor($writes, $manages(District::class));
        Route::resource('sub-districts', SubDistrictController::class)->except('show')
            ->middlewareFor($writes, $manages(SubDistrict::class));
        /*
         * Selling. Plans and prices are ordinary CRUD; subscriptions are not -
         * they belong to an account that already has one, so the operations are
         * grant, extend and re-slot rather than create and delete.
         *
         * Administrators only, reading included: families' contact details and
         * what they pay are not an editor's business.
         */
        Route::resource('plans', PlanController::class)->except('show')
            ->middleware($manages(Plan::class));
        Route::resource('plan-prices', PlanPriceController::class)->except('show')
            ->middleware($manages(PlanPrice::class));

        Route::get('subscriptions', [AdminSubscriptionController::class, 'index'])
            ->middleware($manages(Subscription::class))->name('subscriptions.index');
        Route::get('subscriptions/{user}', [AdminSubscriptionController::class, 'show'])
            ->middleware($manages(Subscription::class))->name('subscriptions.show');
        Route::patch('subscriptions/{user}', [AdminSubscriptionController::class, 'update'])
            ->middleware($manages(Subscription::class))->name('subscriptions.update');

        /*
        | Home-screen banners. The illustration is media-library-backed, hence the
        | extra route to drop it without editing anything else.
        */
        Route::resource('banners', BannerController::class)->except('show')
            ->middlewareFor($writes, $manages(Banner::class));
        Route::delete('banners/{banner}/image', [BannerController::class, 'deleteImage'])
            ->middleware($manages(Banner::class))->name('banners.image.destroy');

        Route::resource('levels', LevelController::class)->except('show')
            ->middlewareFor($writes, $manages(Level::class));
        Route::resource('badges', BadgeController::class)->except('show')
            ->middlewareFor($writes, $manages(Badge::class));
        Route::delete('badges/{badge}/icon', [BadgeController::class, 'deleteIcon'])
            ->middleware($manages(Badge::class))->name('badges.icon.destroy');
        Route::resource('rewards', RewardController::class)->except('show')
            ->middlewareFor($writes, $manages(Reward::class));
        Route::delete('rewards/{reward}/icon', [RewardController::class, 'deleteIcon'])
            ->middleware($manages(Reward::class))->name('rewards.icon.destroy');

        /*
        | Students: look up, inspect activity and certificates, suspend. An
        | administrator may also correct what sign-up collected.
        */
        Route::get('school-options', [UserController::class, 'schoolOptions'])
            ->middleware($manages(Student::class))->name('users.school-options');
        Route::get('users/{student}/edit', [UserController::class, 'edit'])
            ->middleware($manages(Student::class))->name('users.edit');
        Route::put('users/{student}', [UserController::class, 'update'])
            ->middleware($manages(Student::class))->name('users.update');
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::get('users/{student}', [UserController::class, 'show'])->name('users.show');
        Route::patch('users/{student}/status', [UserController::class, 'updateStatus'])->name('users.status');
        Route::get('users/{student}/certificates/{index}', [UserController::class, 'certificate'])
            ->whereNumber('index')->name('users.certificate');

        /*
        | The help desk: students' reports, answered as a conversation.
        */
        Route::get('support', [SupportTicketController::class, 'index'])->name('support.index');
        Route::get('support/{ticket}', [SupportTicketController::class, 'show'])->name('support.show');
        Route::post('support/{ticket}/messages', [SupportTicketController::class, 'reply'])->name('support.reply');
        Route::patch('support/{ticket}/status', [SupportTicketController::class, 'updateStatus'])->name('support.status');

        /*
        | Reporting, all read from the daily rollup rather than the answer records.
        */
        Route::prefix('reports')->name('reports.')->group(function (): void {
            Route::get('leaderboards', [ReportController::class, 'leaderboards'])->name('leaderboards');
            Route::get('subjects', [ReportController::class, 'subjects'])->name('subjects');
            Route::get('schools', [ReportController::class, 'schools'])->name('schools');
            Route::get('question-quality', [ReportController::class, 'questionQuality'])->name('question-quality');
            Route::get('question-bank', [ReportController::class, 'questionBank'])->name('question-bank');
        });

        /*
        | AI connectors: Claude / ChatGPT working in the panel as the signed-in
        | user (the MCP server itself is routes/mcp.php). Every panel user manages
        | their own; administrators see everyone's. The consent screen is here
        | because it needs the panel's session login.
        */
        Route::get('ai-connectors', [McpConnectionController::class, 'index'])->name('mcp.index');
        Route::post('ai-connectors/tokens', [McpConnectionController::class, 'storeToken'])->name('mcp.tokens.store');
        Route::delete('ai-connectors/{connection:uuid}', [McpConnectionController::class, 'destroy'])->name('mcp.destroy');
        Route::get('connect/authorize', [McpConnectionController::class, 'consent'])->name('mcp.consent');
        Route::post('connect/approve', [McpConnectionController::class, 'approve'])->name('mcp.approve');
        Route::post('connect/deny', [McpConnectionController::class, 'deny'])->name('mcp.deny');

        /*
        | Site-wide switches. Administrators only.
        */
        Route::middleware('can:manage-settings')->group(function (): void {
            Route::get('settings', [SettingsController::class, 'edit'])->name('settings.index');
            Route::put('settings', [SettingsController::class, 'update'])->name('settings.update');
            // Cloud buckets for uploads; the list itself is on the settings screen.
            Route::resource('settings/storage', StorageConnectionController::class)
                ->except('show')->names('settings.storage')->parameters(['storage' => 'connection']);
            Route::post('settings/storage/{connection}/test', [StorageConnectionController::class, 'test'])->name('settings.storage.test');
            Route::post('settings/leaderboards/refresh', [SettingsController::class, 'refreshLeaderboards'])->name('settings.leaderboards.refresh');

            // `php artisan migrate --force` from the browser, for a server with
            // no shell. Pending migrations only - see MigrateController.
            Route::get('migrate', MigrateController::class)
                ->middleware('throttle:6,1')->name('migrate');

            // Connect with QuikPair (WhatsApp sender + inbound verification).
            Route::get('whatsapp', [WhatsAppConnectionController::class, 'show'])->name('whatsapp.show');
            Route::post('whatsapp/connect', [WhatsAppConnectionController::class, 'connect'])->name('whatsapp.connect');
            Route::get('whatsapp/callback', [WhatsAppConnectionController::class, 'callback'])->name('whatsapp.callback');
            Route::post('whatsapp/refresh', [WhatsAppConnectionController::class, 'refresh'])->name('whatsapp.refresh');
            Route::post('whatsapp/retry', [WhatsAppConnectionController::class, 'retrySetup'])->name('whatsapp.retry');
            Route::post('whatsapp/test', [WhatsAppConnectionController::class, 'testWebhook'])->name('whatsapp.test');
            Route::post('whatsapp/assistant', [WhatsAppConnectionController::class, 'assistant'])->name('whatsapp.assistant');
            Route::post('whatsapp/assistant/style', [WhatsAppConnectionController::class, 'assistantStyle'])->name('whatsapp.assistant.style');
            Route::post('whatsapp/forms/{form}', [WhatsAppConnectionController::class, 'setUpForm'])->name('whatsapp.forms.setup');
            Route::delete('whatsapp', [WhatsAppConnectionController::class, 'disconnect'])->name('whatsapp.disconnect');

            // Push notifications through Firebase (Android + web).
            Route::get('push', [PushNotificationController::class, 'index'])->name('push.index');
            Route::put('push/credentials', [PushNotificationController::class, 'saveCredentials'])->name('push.credentials.save');
            Route::delete('push/credentials', [PushNotificationController::class, 'removeCredentials'])->name('push.credentials.remove');
            Route::post('push/check', [PushNotificationController::class, 'check'])->name('push.check');
            // Rate limited inside the Actions (PushSendLimit), with the AI connector.
            Route::post('push/broadcasts', [PushNotificationController::class, 'send'])->name('push.send');
            Route::put('push/broadcasts/{broadcast}', [PushNotificationController::class, 'update'])->name('push.update');
            Route::post('push/broadcasts/{broadcast}/cancel', [PushNotificationController::class, 'cancel'])->name('push.cancel');
            Route::post('push/broadcasts/{broadcast}/send-now', [PushNotificationController::class, 'sendNow'])->name('push.send-now');
            Route::get('push/templates/create', [PushTemplateController::class, 'create'])->name('push.templates.create');
            Route::post('push/templates', [PushTemplateController::class, 'store'])->name('push.templates.store');
            Route::get('push/templates/{template}/edit', [PushTemplateController::class, 'edit'])->name('push.templates.edit');
            Route::put('push/templates/{template}', [PushTemplateController::class, 'update'])->name('push.templates.update');
            Route::patch('push/templates/{template}', [PushTemplateController::class, 'toggle'])->name('push.templates.toggle');
            Route::put('push/reminder', [PushNotificationController::class, 'saveReminder'])->name('push.reminder.save');
        });
    });
});
