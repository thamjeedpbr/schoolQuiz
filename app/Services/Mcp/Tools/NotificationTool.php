<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Actions\ComposePushBroadcast;
use App\Enums\Medium;
use App\Enums\PlanAudience;
use App\Enums\PushDestination;
use App\Models\PushBroadcast;
use App\Models\PushTemplate;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use App\Services\Push\PushAudience;
use App\Support\PushCredentials;
use Closure;
use Illuminate\Validation\ValidationException;

/**
 * System -> Push notifications, for an assistant. Every tool here runs the
 * Action the panel's own button runs, for administrators only. The Firebase key
 * is out of reach: all an assistant learns is whether one is connected.
 */
abstract class NotificationTool extends Tool
{
    protected const ABILITY = 'manage-settings';

    /** @return array<string, mixed> the message and its audience, for a tool that writes one */
    protected static function messageProperties(): array
    {
        return [
            'template_id' => ['type' => 'integer', 'description' => 'Start from this saved template (list_notification_templates): its words and destination. Any field also sent here replaces the template\'s.'],
            ...self::wordingProperties(),
            'destination' => ['type' => 'string', 'enum' => PushDestination::values(), 'description' => 'The app screen a tap opens. Default: the template\'s, else notifications.'],
            'question_group_id' => ['type' => 'integer', 'description' => 'With destination question_group: which one. It then goes only to families with a child who can open it.'],
            'audience' => ['type' => 'string', 'enum' => ['everyone', 'account'], 'description' => 'everyone: EVERY family, unless narrowed by grade_id, medium or plan_audience. account: one login, named in `account` (a test on the user\'s own phone).'],
            'account' => ['type' => 'string', 'description' => 'With audience account: its email or phone number.'],
            'grade_id' => ['type' => 'integer', 'description' => 'Only families with a child in this class. An id from list_lookups, not the class number.'],
            'medium' => ['type' => 'string', 'enum' => Medium::values(), 'description' => 'Only families with a child in this medium.'],
            'plan_audience' => ['type' => 'string', 'enum' => PlanAudience::values(), 'description' => 'Only families with a child who has paid, has not, is on the trial, or has no plan.'],
        ];
    }

    /** @return array<string, mixed> */
    protected static function wordingProperties(): array
    {
        $title = (int) config('quiz.push.title_max');
        $body = (int) config('quiz.push.body_max');

        return [
            'title_ml' => ['type' => 'string', 'maxLength' => $title, 'description' => 'Title in Malayalam. A phone shows about 40 characters.'],
            'title_en' => ['type' => 'string', 'maxLength' => $title, 'description' => 'Title in English. At least one language is needed; give both when you can, because each phone shows the language its app is set to.'],
            'body_ml' => ['type' => 'string', 'maxLength' => $body, 'description' => 'Message in Malayalam.'],
            'body_en' => ['type' => 'string', 'maxLength' => $body, 'description' => 'Message in English.'],
        ];
    }

    /**
     * Fills in the panel's notification form and submits it.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function compose(array $args, string $when, McpContext $context): array
    {
        $context->authorize(self::ABILITY);
        $this->refuseUnknown($args);

        $form = ['when' => $when];

        if (isset($args['template_id'])) {
            $template = $this->template($args['template_id']);

            if (! $template->is_active) {
                throw new ToolError("Template #{$template->id} is switched off. Switch it on first, or use another.");
            }

            $form += array_filter($template->fields(), fn (string $text): bool => $text !== '');
        }

        unset($args['template_id']);
        $form = [...$form, ...$args];

        $broadcast = $this->running(fn (): PushBroadcast => app(ComposePushBroadcast::class)($form, $context->user));

        return $broadcast->wasRecentlyCreated
            ? $this->report($broadcast, $context)
            : ['already_done' => true, 'note' => 'You made exactly this notification a moment ago, so it was NOT sent or scheduled a second time. Tell the user it went through once.']
                + $this->report($broadcast, $context);
    }

    /**
     * What a notification is doing and whom it reaches, for the person and for
     * the audit row.
     *
     * @return array<string, mixed>
     */
    protected function report(PushBroadcast $broadcast, McpContext $context): array
    {
        $scheduled = $broadcast->status === PushBroadcast::SCHEDULED;
        $reach = PushAudience::reach($broadcast);

        $context->summary = "notification #{$broadcast->id} ".($scheduled ? 'scheduled for '.$broadcast->scheduled_at?->format('j M Y, g:i a') : 'sent')
            ." to {$broadcast->audienceLabel()} ({$reach['families']} families)";

        $phones = PushCredentials::ready()
            ? "{$reach['devices']} phones and browsers"
            : 'no phones, because Firebase is not connected (System -> Push notifications -> Connection)';

        return [
            'result' => $scheduled
                ? "Scheduled. As things stand it goes to {$reach['families']} families, {$phones}."
                : "On its way to {$reach['families']} families, {$phones}. Families without a phone registered see it in the app's notification list.",
            'sent_to' => ['audience' => $broadcast->audienceLabel(), 'families' => $reach['families'], 'devices' => PushCredentials::ready() ? $reach['devices'] : 0],
            'notification' => self::present($broadcast),
        ];
    }

    /** @return array<string, mixed> */
    protected static function present(PushBroadcast $broadcast): array
    {
        return [
            'id' => $broadcast->id,
            'status' => $broadcast->status,
            'title' => $broadcast->title,
            'body' => $broadcast->body,
            'destination' => $broadcast->destination->value,
            'opens' => $broadcast->destinationLabel(),
            'audience' => $broadcast->audienceLabel(),
            'scheduled_at' => $broadcast->scheduled_at?->toIso8601String(),
            'repeat' => $broadcast->repeat?->value,
            'repeat_until' => $broadcast->repeat_until?->toDateString(),
            'by' => $broadcast->sender?->name,
            // Filled in as the queue delivers it; zero until then.
            'families_reached' => $broadcast->accounts,
            'devices' => $broadcast->devices,
            'delivered' => $broadcast->delivered,
            'failed' => $broadcast->failed,
            'note' => $broadcast->note,
            'created_at' => $broadcast->created_at?->toIso8601String(),
            'updated_at' => $broadcast->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    protected static function presentTemplate(PushTemplate $template): array
    {
        return [
            'id' => $template->id,
            'moment' => $template->moment->value,
            'title' => $template->title,
            'body' => $template->body,
            'destination' => $template->destination->value,
            'is_active' => $template->is_active,
            'created_at' => $template->created_at?->toIso8601String(),
            'updated_at' => $template->updated_at?->toIso8601String(),
        ];
    }

    protected function template(mixed $id): PushTemplate
    {
        return (is_numeric($id) ? PushTemplate::query()->find((int) $id) : null)
            ?? throw new ToolError('That template does not exist. See list_notification_templates.');
    }

    protected function notification(mixed $id): PushBroadcast
    {
        return (is_numeric($id) ? PushBroadcast::query()->find((int) $id) : null)
            ?? throw new ToolError('That notification does not exist. See list_notifications.');
    }

    /**
     * The panel's own complaint, handed to the assistant.
     *
     * @template T
     *
     * @param  Closure(): T  $action
     * @return T
     */
    protected function running(Closure $action): mixed
    {
        try {
            return $action();
        } catch (ValidationException $e) {
            // `broadcast` is about the whole thing, not a field to correct.
            throw isset($e->errors()['broadcast'])
                ? new ToolError($e->errors()['broadcast'][0])
                : new ToolError('Nothing was sent or saved. Fix these fields and try again.', ['errors' => $e->errors()]);
        }
    }
}
