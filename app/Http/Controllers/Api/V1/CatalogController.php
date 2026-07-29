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
use App\Models\School;
use App\Models\State;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Support\CurrentStudent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lookup data for the registration form and the app's filters. All public - none
 * of it is student-specific except `subjects`, which narrows to the caller's class
 * when they are logged in.
 */
final class CatalogController extends BaseController
{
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

    /** The exam boards - LSS, USS, NMMS, and anything an admin has added. */
    public function examCategories(): JsonResponse
    {
        return $this->ok(ExamCategoryResource::collection(
            ExamCategory::query()->active()->with('grades')->ordered()->get(),
        ));
    }

    /**
     * Subjects for the current student's class and every class below it.
     *
     * Reads the student rather than the account: two children on one login are in
     * different classes and see different subject lists.
     */
    public function subjects(Request $request): JsonResponse
    {
        $gradeNumber = CurrentStudent::tryFrom($request)?->grade?->number;

        $subjects = Subject::query()
            ->active()
            ->when($gradeNumber !== null, fn ($q) => $q->forGradeUpTo($gradeNumber))
            ->ordered()
            ->get();

        return $this->ok(SubjectResource::collection($subjects));
    }

    public function states(): JsonResponse
    {
        return $this->ok(GeoResource::collection(
            State::query()->active()->orderBy('name_en')->get(),
        ));
    }

    public function districts(Request $request): JsonResponse
    {
        $districts = District::query()
            ->active()
            ->when($request->integer('state_id'), fn ($q, $id) => $q->where('state_id', $id))
            ->orderBy('name_en')
            ->get();

        return $this->ok(GeoResource::collection($districts));
    }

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
     */
    public function schools(Request $request): JsonResponse
    {
        $schools = School::query()
            ->active()
            ->with(['subDistrict', 'district'])
            ->when($request->filled('search'), fn ($q) => $q->search($request->string('search')->value()))
            ->when($request->integer('district_id'), fn ($q, $id) => $q->where('district_id', $id))
            ->when($request->integer('sub_district_id'), fn ($q, $id) => $q->where('sub_district_id', $id))
            ->orderBy('name_en')
            ->paginate(perPage: min($request->integer('per_page', 25), 100));

        return $this->paginated($schools, SchoolResource::class);
    }
}
