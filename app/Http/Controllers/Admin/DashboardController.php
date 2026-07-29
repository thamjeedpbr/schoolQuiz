<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\ContentStatus;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\School;
use App\Models\User;
use App\Support\PeriodKey;
use Illuminate\Contracts\View\View;

final class DashboardController extends AdminController
{
    public function __invoke(): View
    {
        return $this->view('dashboard', [
            'stats' => [
                'Questions live' => Question::query()->where('status', ContentStatus::Active)->count(),
                'Questions draft' => Question::query()->where('status', ContentStatus::Draft)->count(),
                'Students' => User::query()->role('student')->count(),
                'Schools' => School::query()->count(),
                'Answers today' => QuestionResponse::query()->whereDate('answered_at', PeriodKey::day())->count(),
                'Answers all time' => QuestionResponse::query()->count(),
            ],

            // Questions almost everyone gets wrong are usually mis-tagged or have a
            // bad answer key - this is the fastest way to spot them.
            'weakest' => Question::query()
                ->with(['subject', 'grade'])
                ->whereRaw('(correct_count + wrong_count) >= 5')
                ->orderByRaw('correct_count / NULLIF(correct_count + wrong_count, 0) ASC')
                ->limit(10)
                ->get(),

            'recentDrafts' => Question::query()
                ->with(['subject', 'grade'])
                ->where('status', ContentStatus::Draft)
                ->latest('id')
                ->limit(10)
                ->get(),
        ]);
    }
}
