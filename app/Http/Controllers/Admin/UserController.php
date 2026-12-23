<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\EditStudentProfile;
use App\Actions\FindTopperTitles;
use App\Enums\Medium;
use App\Enums\UserStatus;
use App\Http\Controllers\Whatsapp\CertificateController;
use App\Http\Requests\Admin\UpdateStudentProfileRequest;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\School;
use App\Models\Student;
use App\Models\SubDistrict;
use App\Services\Certificates\CertificateImage;
use App\Services\Reports\StudentOverview;
use App\Support\AdminCategory;
use App\Support\AppSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Students.
 *
 * A student is a child on an account, not the account itself - so this lists
 * children, and the account's email and phone are shown for support.
 *
 * Deliberately not full CRUD: an admin can look a student up, see their activity,
 * suspend an account and correct what sign-up collected, but does not create or
 * delete children, or edit answers, points or progress - those are derived from
 * what the student actually did.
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

    public function edit(Student $student): View
    {
        $student->load(['account', 'school']);

        // What the child has now is always offered, even if since switched off.
        $live = fn (Builder $q, ?int $current) => $q
            ->where(fn (Builder $w) => $w->where('is_active', true)->orWhere('id', $current));

        return $this->view('users.edit', [
            'student' => $student,
            'grades' => Grade::query()->orderBy('number')->pluck('number', 'id')
                ->map(fn (int $n): string => "Class {$n}")->all(),
            'categories' => ExamCategory::query()->tap(fn (Builder $q) => $live($q, $student->exam_category_id))
                ->orderBy('order')->get()
                ->mapWithKeys(fn (ExamCategory $c): array => [$c->id => $c->translate('name')])->all(),
            'districts' => District::query()->tap(fn (Builder $q) => $live($q, $student->district_id))
                ->orderBy('name_en')->pluck('name_en', 'id')->all(),
            'subDistricts' => SubDistrict::query()->tap(fn (Builder $q) => $live($q, $student->sub_district_id))
                ->orderBy('name_en')->get(['id', 'name_en', 'district_id']),
            'schools' => $this->schoolsIn(
                (int) (old('sub_district_id') ?? $student->sub_district_id),
                $student->school_id,
            ),
            'media' => Medium::options(),
        ]);
    }

    public function update(UpdateStudentProfileRequest $request, Student $student, EditStudentProfile $editStudent): RedirectResponse
    {
        $editStudent($student, $request->validated());

        return $this->done('admin.users.show', 'Profile saved.', ['student' => $student]);
    }

    /** The school dropdown, filled once a sub district is picked. */
    public function schoolOptions(Request $request): JsonResponse
    {
        return response()->json($this->schoolsIn($request->integer('sub_district_id')));
    }

    /** @return list<array{id: int, name: string}> */
    private function schoolsIn(int $subDistrictId, ?int $current = null): array
    {
        return School::query()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $live) => $live->where('sub_district_id', $subDistrictId)->where('is_active', true))
                ->orWhere('id', $current))
            ->orderBy('name_en')
            ->get(['id', 'name_en', 'code'])
            ->map(fn (School $school): array => ['id' => $school->id, 'name' => $school->displayName()])
            ->values()
            ->all();
    }

    /** Suspend or restore an account. */
    public function updateStatus(Request $request, Student $student): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(UserStatus::class)],
        ]);

        $student->forceFill(['status' => $data['status']])->save();

        return back()->with('status', 'Student account updated.');
    }
}
