<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\IssueStudentToken;
use App\Actions\RegisterStudent;
use App\Http\Requests\StoreStudentRequest;
use App\Http\Requests\UpdateStudentRequest;
use App\Http\Resources\StudentResource;
use App\Models\ExamCategory;
use App\Models\Student;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Managing the children on an account, and switching between them.
 *
 * Every route here checks the student belongs to the caller's account. That is the
 * one place ownership is enforced, because everywhere else the student arrives on
 * the token rather than as a parameter.
 */
final class StudentController extends BaseController
{
    private const RELATIONS = ['grade', 'school', 'examCategory'];

    /** The family dashboard: every child with their progress. */
    public function index(Request $request): JsonResponse
    {
        $students = $request->user()->students()
            ->with(self::RELATIONS)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->get();

        return $this->ok(StudentResource::collection($students));
    }

    public function store(StoreStudentRequest $request, RegisterStudent $register): JsonResponse
    {
        $student = $register->addStudent($request->user(), $request->validated());

        return $this->created(new StudentResource($student), 'Student added.');
    }

    public function show(Request $request, Student $student): JsonResponse
    {
        $this->assertOwned($request, $student);

        return $this->ok(new StudentResource($student->load(self::RELATIONS)));
    }

    public function update(UpdateStudentRequest $request, Student $student): JsonResponse
    {
        $this->assertOwned($request, $student);

        $data = $request->validated();

        // Choosing an exam board explicitly locks it, so later class changes leave
        // it alone; clearing it hands the student back to automatic derivation.
        if (array_key_exists('exam_category_id', $data)) {
            $student->exam_category_locked = $data['exam_category_id'] !== null;

            if ($data['exam_category_id'] === null) {
                $data['exam_category_id'] = ExamCategory::forGrade(
                    $data['grade_id'] ?? $student->grade_id,
                )?->id;
            }
        }

        $student->fill($data)->save();

        return $this->ok(
            new StudentResource($student->fresh(self::RELATIONS)),
            'Student updated.',
        );
    }

    /**
     * Removes a child from the account.
     *
     * Their answers and rankings go with them - keeping orphaned history would
     * leave a student on the leaderboards that nobody can open.
     */
    public function destroy(Request $request, Student $student): JsonResponse
    {
        $this->assertOwned($request, $student);

        if ($request->user()->students()->count() === 1) {
            return $this->fail(
                'An account needs at least one student.',
                422,
                errorCode: 'LAST_STUDENT',
            );
        }

        $wasDefault = $student->is_default;
        $student->delete();

        if ($wasDefault) {
            $next = $request->user()->students()->orderBy('id')->first();
            $next?->forceFill(['is_default' => true])->save();
        }

        return $this->ok(null, 'Student removed.');
    }

    /**
     * Switches to a child: returns a token bound to them.
     *
     * The old token stays valid, so a shared tablet can keep separate sessions per
     * child rather than fighting over one "currently selected" flag.
     */
    public function token(Request $request, Student $student, IssueStudentToken $issueToken): JsonResponse
    {
        $this->assertOwned($request, $student);

        return $this->ok([
            'token' => $issueToken(
                $request->user(),
                $student,
                $request->string('device_name', 'app')->value(),
            ),
            'student' => new StudentResource($student->load(self::RELATIONS)),
        ], "Now answering as {$student->name}.");
    }

    /** Which child the app opens on next time. */
    public function makeDefault(Request $request, Student $student, RegisterStudent $register): JsonResponse
    {
        $this->assertOwned($request, $student);

        $register->makeDefault($student);

        return $this->ok(new StudentResource($student->fresh(self::RELATIONS)), 'Default student set.');
    }

    private function assertOwned(Request $request, Student $student): void
    {
        abort_unless($student->user_id === $request->user()->id, 403, 'That student is not on your account.');
    }
}
