<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\PushDestination;
use App\Enums\PushMoment;
use App\Models\PushTemplate;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/** Validates and saves a notification template, for the panel and the AI connector. */
final class SavePushTemplate
{
    /**
     * @param  array<string, mixed>  $input  the whole form
     */
    public function __invoke(array $input, User $by, ?PushTemplate $template = null): PushTemplate
    {
        $data = Validator::make($input, [
            ...ComposePushBroadcast::wordingRules(),
            'moment' => ['required', Rule::enum(PushMoment::class)],
            // A question group comes and goes; a template that opens one would
            // soon lead nowhere. It is picked when the notification is written.
            'destination' => ['required', Rule::enum(PushDestination::class)->except([PushDestination::QuestionGroup])],
            'is_active' => ['required', 'boolean'],
        ], ComposePushBroadcast::wordingMessages())->validate();

        $template ??= new PushTemplate;

        $template->fill([
            'moment' => $data['moment'],
            'title' => array_filter(['ml' => $data['title_ml'] ?? null, 'en' => $data['title_en'] ?? null]),
            'body' => array_filter(['ml' => $data['body_ml'] ?? null, 'en' => $data['body_en'] ?? null]),
            'destination' => $data['destination'],
            'is_active' => (bool) $data['is_active'],
            'updated_by' => $by->id,
        ])->save();

        return $template;
    }
}
