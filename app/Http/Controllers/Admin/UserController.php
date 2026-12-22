<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\UserStatus;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\QuestionResponse;
use App\Models\Student;
use App\Models\UserSubjectProgress;
use App\Support\AdminCategory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Students, read-mostly.
 *
 * A student is a child on an account, not the account itself - so this lists
 * children, and the account's email and phone are shown for support.
 *
 * Deliberately not full CRUD: an admin can look a student up, see their activity
 * and suspend an account, but does not edit answers, points or progress - those are
 * derived from what the student actually did.
 */
final class UserController extends AdminController
{
    public function index(Request $request): View
    {
        // The working category's students: each category is its own track.
        $users = ExamCategory::narrow(Student::query(), 'students.exam_category_id', AdminCategory::id())
            ->with(['grade', 'school', 'examCategory', 'account'])
            ->when($request->filled('search'), function ($q) use ($request): void {
                $term = $request->string('search')->value();
                // Search the child's name, or the account's email and phone -
                // support calls usually start from the parent's contact details.
                $q->where(fn ($inner) => $inner
                    ->where('name', 'like', "%{$term}%")
                    ->orWhereHas('account', fn ($account) => $account
                        ->where('email', 'like', "%{$term}%")
                        ->orWhere('phone', 'like', "%{$term}%")));
            })
            ->when($request->integer('grade_id'), fn ($q, $id) => $q->where('grade_id', $id))
            ->when($request->integer('district_id'), fn ($q, $id) => $q->where('district_id', $id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest('id')
            ->paginate(25)
            ->withQueryString();

        return $this->view('users.index', [
            'users' => $users,
            'grades' => Grade::query()->orderBy('number')->pluck('number', 'id')
                ->map(fn (int $n): string => "Class {$n}")->all(),
            'districts' => District::query()->orderBy('name_en')->pluck('name_en', 'id')->all(),
            'statuses' => UserStatus::options(),
        ]);
    }

    public function show(Student $student): View
    {
        return $this->view('users.show', [
            'student' => $student->load(['grade', 'school.district', 'examCategory', 'account']),

            'subjects' => UserSubjectProgress::query()
                ->where('student_id', $student->id)
                ->with('subject')
                ->get(),

            'recent' => QuestionResponse::query()
                ->where('student_id', $student->id)
                ->with('question')
                ->latest('answered_at')
                ->limit(25)
                ->get(),

            'statuses' => UserStatus::options(),
        ]);
    }

    /** Suspend or restore an account. Nothing else about a student is editable here. */
    public function updateStatus(Request $request, Student $student): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(UserStatus::class)],
        ]);

        $student->forceFill(['status' => $data['status']])->save();

        return back()->with('status', 'Student account updated.');
    }
}
