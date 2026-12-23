<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Http\Controllers\Admin\PushNotificationController;
use App\Notifications\DailyQuizReminder;
use App\Services\Mcp\GamificationSettings;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** System -> Push notifications: the daily quiz reminder, saved as the panel's form saves it. */
final class SaveDailyQuizReminder extends Tool
{
    public function __construct(private readonly GamificationSettings $settings) {}

    public function name(): string
    {
        return 'save_daily_quiz_reminder';
    }

    public function title(): string
    {
        return 'Change the daily quiz reminder';
    }

    public function description(): string
    {
        return 'The push notification sent once a day to families whose children have not done today\'s Daily Quiz. Changes only the fields sent. It MESSAGES REAL FAMILIES: show the user the exact wording and time and wait for a clear yes before switching it on. Switched on within '.(int) config('quiz.push.reminder_window_minutes').' minutes after its time, today\'s goes out at once. See get_gamification_settings for what is set now. Administrators only.';
    }

    public function inputSchema(): array
    {
        $title = (int) config('quiz.push.title_max');
        $body = (int) config('quiz.push.body_max');
        $names = DailyQuizReminder::NAMES;

        return self::schema([
            'enabled' => ['type' => 'boolean', 'description' => 'Send it every day.'],
            'time' => ['type' => 'string', 'description' => 'HH:MM, 24-hour India time, from '.config('quiz.push.reminder_earliest').' to '.config('quiz.push.reminder_latest').'.'],
            'title_en' => ['type' => ['string', 'null'], 'maxLength' => $title, 'description' => 'In English. At least one language is needed.'],
            'title_ml' => ['type' => ['string', 'null'], 'maxLength' => $title, 'description' => 'In Malayalam.'],
            'body_en' => ['type' => ['string', 'null'], 'maxLength' => $body, 'description' => "In English. Write {$names} where the children's names go."],
            'body_ml' => ['type' => ['string', 'null'], 'maxLength' => $body, 'description' => "In Malayalam. Write {$names} where the children's names go."],
        ]);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('manage-settings');
        $this->refuseUnknown($args);

        if ($args === []) {
            throw new ToolError('Send at least one field to change.');
        }

        // The whole form, as the panel posts it: what is saved now, with the
        // fields that were sent laid over it.
        $form = PushNotificationController::reminderForm();

        foreach ($args as $field => $value) {
            $form["reminder_{$field}"] = $value;
        }

        try {
            PushNotificationController::storeReminder(Request::create('/', 'POST', $form), $context->user->id);
        } catch (ValidationException $e) {
            throw new ToolError('Validation failed. Fix these fields and try again.', [
                'errors' => collect($e->errors())
                    ->mapWithKeys(fn (array $messages, string $key): array => [substr($key, strlen('reminder_')) => $messages])
                    ->all(),
            ]);
        }

        $reminder = $this->settings->reminder();
        $context->summary = 'daily quiz reminder '.($reminder['enabled'] ? "on at {$reminder['time']}" : 'off').' (changed: '.implode(', ', array_keys($args)).')';

        return ['status' => PushNotificationController::reminderStatus(), 'daily_quiz_reminder' => $reminder];
    }
}
