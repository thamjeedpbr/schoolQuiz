<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\FindTopperTitles;
use App\Enums\UserStatus;
use App\Http\Controllers\Whatsapp\CertificateController;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Student;
use App\Support\AdminCategory;
use App\Services\Certificates\CertificateImage;
use App\Services\Reports\StudentOverview;
use App\Support\AppSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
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
            ->with(['grade', 'school', 'examCategory', 'account', 'accessTokens'])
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
            ->when(
                $request->string('sort')->value() === 'active',
                // The later of answering and signing in - the same moment the
                // "Last active" column shows. Never-active students sort last.
                fn ($q) => $q->orderByDesc(DB::raw(
                    "greatest(coalesce(students.last_active_at, '1000-01-01'),"
                    ." coalesce((select users.last_active_at from users where users.id = students.user_id), '1000-01-01'))"
                )),
            )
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

    /**
     * Everything about one child on one page: profile, account, when they were
     * last seen and how they sign in, progress, certificates and help-desk
     * history. Gathered by StudentOverview.
     */
    public function show(Student $student, StudentOverview $overview): View
    {
        return $this->view('users.show', [
            ...$overview->for($student),
            'statuses' => UserStatus::options(),
        ]);
    }

    /**
     * One of the certificates the child holds right now, as the picture the
     * app and WhatsApp hand them - `index` is its place in FindTopperTitles.
     */
    public function certificate(Student $student, int $index, FindTopperTitles $titles, CertificateImage $image): Response
    {
        abort_unless(AppSettings::certificatesEnabled(), 404);

        $title = $titles($student)[$index] ?? null;
        abort_if($title === null, 404);

        return response($image->forStudent($student, $title), 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="'.CertificateController::fileName((string) $student->name).'"',
            'Cache-Control' => 'private, no-store',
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
