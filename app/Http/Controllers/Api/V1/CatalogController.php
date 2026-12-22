<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\Medium;
use App\Http\Resources\ExamCategoryResource;
use App\Http\Resources\GeoResource;
use App\Http\Resources\GradeResource;
use App\Http\Resources\SchoolResource;
use App\Http\Resources\SubjectResource;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Question;
use App\Models\School;
use App\Models\State;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Support\CurrentStudent;
use App\Support\CurrentSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lookup data for the registration form and the app's filters. All public - none
 * of it is student-specific except `subjects`, which narrows to the caller's class
 * when they are logged in.
 *
 * @group Catalogue
 */
final class CatalogController extends BaseController
{
    /**
     * Classes 1-10.
     *
     * @unauthenticated
     */
    public function grades(): JsonResponse
    {
        return $this->ok(GradeResource::collection(
            Grade::query()->active()->orderBy('number')->get(),
        ));
    }

    /**
     * The medium options for the registration form - Malayalam or English.
     *
     * Each label is written in its own language, so a student reading the dropdown
     * recognises their medium without already knowing the other one.
     *
     * @unauthenticated
     */
    public function mediums(): JsonResponse
    {
        return $this->ok(
            array_map(
                static fn (Medium $medium): array => [
                    'value' => $medium->value,
                    'label' => $medium->label(),
                    'native_label' => $medium->nativeLabel(),
                ],
                Medium::cases(),
            ),
        );
    }

    /**
     * The exam boards - LSS, USS, NMMS, and anything an admin has added.
     *
     * Which classes belong to which board is data, not code: an admin moves a
     * class between boards without a deploy.
     *
     * @unauthenticated
     */
    public function examCategories(): JsonResponse
    {
        return $this->ok(ExamCategoryResource::collection(
            ExamCategory::query()->active()->with('grades')->ordered()->get(),
        ));
    }

    /**
     * The subjects this student can actually practise.
     *
     * A subject is listed when it has at least one question the feed could
     * serve them - their medium, their class or below, their plan. That is the
     * whole test: a subject with nothing to serve is never listed, and a new
     * subject appears the moment its first question is published, without
     * anyone linking it to a class first.
     *
     * Reads the student rather than the account: two children on one login are in
     * different classes and see different subject lists. An account-level token
     * gets every subject with any live question.
     */
    public function subjects(Request $request): JsonResponse
    {
        $student = CurrentStudent::tryFrom($request);
        $premium = $student?->account !== null && CurrentSubscription::allowsPremium($student->account);

        // Each exam category has its own subjects. An account-level token has
        // no student, and so gets the default category's.
        $subjects = Subject::query()
            ->active()
            ->inExamCategory($student?->exam_category_id)
            ->whereIn('id', ($student !== null
                ? Question::query()->availableTo($student, $premium)
                : Question::query()->servable()->inExamCategory(null)->where('questions.is_general', true)
            )->select('questions.subject_id'))
            ->ordered()
            ->get();

        return $this->ok(SubjectResource::collection($subjects));
    }

    /**
     * Kerala, and anywhere else an admin has added.
     *
     * @unauthenticated
     */
    public function states(): JsonResponse
    {
        return $this->ok(GeoResource::collection(
            State::query()->active()->orderBy('name_en')->get(),
        ));
    }

    /**
     * Districts, optionally within one state.
     *
     * @unauthenticated
     */
    public function districts(Request $request): JsonResponse
    {
        $districts = District::query()
            ->active()
            ->when($request->integer('state_id'), fn ($q, $id) => $q->where('state_id', $id))
            ->orderBy('name_en')
            ->get();

        return $this->ok(GeoResource::collection($districts));
    }

    /**
     * Educational sub-districts, optionally within one district.
     *
     * @unauthenticated
     */
    public function subDistricts(Request $request): JsonResponse
    {
        $subDistricts = SubDistrict::query()
            ->active()
            ->when($request->integer('district_id'), fn ($q, $id) => $q->where('district_id', $id))
            ->orderBy('name_en')
            ->get();

        return $this->ok(GeoResource::collection($subDistricts));
    }

    /**
     * The registration dropdown. Searches the English name, the Malayalam name and
     * the official school code; paginated because the master list runs to
     * thousands of rows.
     *
     * Filters, sorts and includes may also be given in the package form -
     * `filter[district_id]=3&sort=-code&include=district`. Anything not offered
     * is rejected with `INVALID_QUERY` rather than quietly ignored.
     *
     * @unauthenticated
     */
    public function schools(Request $request): JsonResponse
    {
        // What may be filtered, sorted and included is declared on the School
        // model, not here - see Support\Http\BuildsListQueries. `active()` stays
        // outside it: an inactive school is not something a caller may ask for.
        $schools = $this->filtered(School::query()->active()->with(['subDistrict', 'district']), $request)
            ->paginate(perPage: min($request->integer('per_page', 25), 100));

        return $this->paginated($schools, SchoolResource::class);
    }
}
