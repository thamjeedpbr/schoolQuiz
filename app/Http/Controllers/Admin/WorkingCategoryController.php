<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\ExamCategory;
use App\Support\AdminCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Switches the exam category the panel is working on (the sidebar dropdown). */
final class WorkingCategoryController extends AdminController
{
    public function __invoke(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'exam_category_id' => ['required', 'integer', Rule::exists(ExamCategory::class, 'id')->where('is_active', true)],
        ]);

        AdminCategory::set((int) $validated['exam_category_id']);

        $category = AdminCategory::current();

        // Back to where they were, unless that was one record: an edit screen for
        // a question of the old category is not something to land on.
        $back = url()->previous();
        $target = preg_match('#/admin/[^?]+/\d+(/|$|\?)#', parse_url($back, PHP_URL_PATH).'/') === 1
            ? route('admin.dashboard')
            : $back;

        return redirect()->to($target)
            ->with('status', 'Now working on '.($category?->translate('name') ?? 'the default category').'.');
    }
}
