<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\SavePushTemplate;
use App\Enums\PushDestination;
use App\Enums\PushMoment;
use App\Models\PushTemplate;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The saved messages on System -> Push notifications -> Templates. The list is a
 * tab of PushNotificationController; saving is SavePushTemplate, which the AI
 * connector uses too. None is deleted, only switched off.
 */
final class PushTemplateController extends AdminController
{
    public function create(): View
    {
        return $this->form(null);
    }

    public function edit(PushTemplate $template): View
    {
        return $this->form($template);
    }

    public function store(Request $request, SavePushTemplate $save): RedirectResponse
    {
        $save($request->all(), $this->admin($request));

        return $this->saved('Template saved.');
    }

    public function update(Request $request, PushTemplate $template, SavePushTemplate $save): RedirectResponse
    {
        $save($request->all(), $this->admin($request), $template);

        return $this->saved('Template saved.');
    }

    /** The switch in the list. */
    public function toggle(Request $request, PushTemplate $template): RedirectResponse
    {
        $active = $request->validate(['is_active' => ['required', 'boolean']])['is_active'];
        $template->update(['is_active' => (bool) $active, 'updated_by' => $request->user()?->id]);

        return $this->saved($template->is_active
            ? 'Switched on.'
            : 'Switched off. It is no longer offered when writing a notification.');
    }

    private function form(?PushTemplate $template): View
    {
        return $this->view('push.template', [
            'template' => $template,
            'moments' => PushMoment::options(),
            // A question group is chosen when the notification is written.
            'destinations' => array_map(
                fn (array $options): array => array_diff_key($options, [PushDestination::QuestionGroup->value => true]),
                PushDestination::grouped(),
            ),
            'titleMax' => (int) config('quiz.push.title_max'),
            'bodyMax' => (int) config('quiz.push.body_max'),
        ]);
    }

    private function saved(string $message): RedirectResponse
    {
        return $this->done('admin.push.index', $message, ['tab' => 'templates']);
    }

    private function admin(Request $request): User
    {
        return $request->user() ?? abort(401);
    }
}
