<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Support\AppSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * System -> Settings: site-wide switches that take effect without a deploy.
 *
 * Administrators only (`can:manage-settings` on the routes). Each switch is a
 * row in `settings`; Support\AppSettings reads them and falls back to
 * config/quiz.php for any never saved.
 */
final class SettingsController extends AdminController
{
    public function edit(): View
    {
        return $this->view('settings.edit', [
            'showAnswerExplanations' => AppSettings::showAnswerExplanations(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'show_answer_explanations' => ['required', 'boolean'],
        ]);

        AppSettings::set(
            AppSettings::SHOW_ANSWER_EXPLANATIONS,
            (bool) $data['show_answer_explanations'],
            $request->user()?->id,
        );

        return $this->done('admin.settings.index', 'Settings saved.');
    }
}
