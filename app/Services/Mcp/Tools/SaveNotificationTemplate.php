<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Actions\SavePushTemplate;
use App\Enums\PushDestination;
use App\Enums\PushMoment;
use App\Models\PushTemplate;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

/** The Templates tab's form. A partial edit starts from what is saved now. */
final class SaveNotificationTemplate extends NotificationTool
{
    public function name(): string
    {
        return 'save_notification_template';
    }

    public function title(): string
    {
        return 'Add or change a notification template';
    }

    public function description(): string
    {
        return 'Saves a push notification message for later use. Sends nothing. Without `id` it adds one; with `id` it changes only the fields sent. Switch one off with is_active false (nothing is deleted). Read by children in Classes 1-10 and their parents: short, warm and funny, never shaming, scary or pushy, and written for girls and boys alike. Administrators only.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'id' => ['type' => 'integer', 'description' => 'The template to change. Leave out to add one.'],
            ...self::wordingProperties(),
            'moment' => ['type' => 'string', 'enum' => PushMoment::values(), 'description' => 'When it is meant for. Default: other.'],
            'destination' => [
                'type' => 'string',
                'enum' => array_values(array_diff(PushDestination::values(), [PushDestination::QuestionGroup->value])),
                'description' => 'The app screen a tap opens. Default: home.',
            ],
            'is_active' => ['type' => 'boolean', 'description' => 'Offered when writing a notification. Default: true.'],
        ]);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize(self::ABILITY);
        $this->refuseUnknown($args);

        $template = isset($args['id']) ? $this->template($args['id']) : null;
        unset($args['id']);

        if ($args === []) {
            throw new ToolError('Send at least one field to save.');
        }

        $form = $template === null
            ? ['moment' => PushMoment::Other->value, 'destination' => PushDestination::Home->value, 'is_active' => true]
            : [...$template->fields(), 'moment' => $template->moment->value, 'is_active' => $template->is_active];

        $saved = $this->running(fn (): PushTemplate => app(SavePushTemplate::class)([...$form, ...$args], $context->user, $template));
        $context->summary = "notification template #{$saved->id} ".($template === null ? 'added' : 'changed ('.implode(', ', array_keys($args)).')');

        return ['template' => self::presentTemplate($saved->refresh())];
    }
}
