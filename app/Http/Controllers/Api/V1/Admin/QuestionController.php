<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Admin;

use App\Actions\SaveQuestion;
use App\Enums\ContentStatus;
use App\Http\Controllers\Api\V1\BaseController;
use App\Http\Requests\Admin\StoreQuestionRequest;
use App\Http\Requests\Admin\UpdateQuestionRequest;
use App\Http\Resources\AdminQuestionResource;
use App\Models\Question;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class QuestionController extends BaseController
{
    private const RELATIONS = ['grade', 'subject', 'topic', 'examCategory', 'options'];

    public function index(Request $request): JsonResponse
    {
        $questions = Question::query()
            ->with(self::RELATIONS)
            ->when($request->filled('medium'), fn ($q) => $q->where('medium', $request->string('medium')))
            ->when($request->integer('grade_id'), fn ($q, $id) => $q->where('grade_id', $id))
            ->when($request->integer('subject_id'), fn ($q, $id) => $q->where('subject_id', $id))
            ->when($request->integer('topic_id'), fn ($q, $id) => $q->where('topic_id', $id))
            ->when($request->integer('exam_category_id'), fn ($q, $id) => $q->where('exam_category_id', $id))
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')))
            ->when($request->filled('difficulty'), fn ($q) => $q->where('difficulty', $request->string('difficulty')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('search'), fn ($q) => $q->where('body', 'like', '%'.$request->string('search')->value().'%'))
            ->latest('id')
            ->paginate(perPage: min($request->integer('per_page', 25), 100));

        return $this->paginated($questions, AdminQuestionResource::class);
    }

    public function store(StoreQuestionRequest $request, SaveQuestion $save): JsonResponse
    {
        $question = $save->create($request->validated(), $request->user()->id);

        return $this->created(
            new AdminQuestionResource($question->load(self::RELATIONS)),
            'Question created.',
        );
    }

    public function show(Question $question): JsonResponse
    {
        return $this->ok(new AdminQuestionResource($question->load(self::RELATIONS)));
    }

    public function update(UpdateQuestionRequest $request, Question $question, SaveQuestion $save): JsonResponse
    {
        $question = $save->update($question, $request->validated());

        return $this->ok(
            new AdminQuestionResource($question->load(self::RELATIONS)),
            'Question updated.',
        );
    }

    public function destroy(Question $question): JsonResponse
    {
        // Archived rather than deleted: past answers reference it, and the cached
        // stats are what the question-quality report is built from.
        $question->archive();

        return $this->ok(null, 'Question archived.');
    }

    /** Publish a question - the only status the feed will serve. */
    public function activate(Question $question): JsonResponse
    {
        $question->forceFill([
            'status' => ContentStatus::Active,
            'approved_by' => request()->user()->id,
            'approved_at' => now(),
        ])->save();

        return $this->ok(
            new AdminQuestionResource($question->load(self::RELATIONS)),
            'Question is now live.',
        );
    }

    /** Bulk status change - how a batch of imported questions goes live at once. */
    public function bulkStatus(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'exists:questions,id'],
            'status' => ['required', Rule::enum(ContentStatus::class)],
        ]);

        $updated = Question::query()
            ->whereIn('id', $data['ids'])
            ->update(['status' => $data['status']]);

        return $this->ok(['updated' => $updated], "{$updated} questions updated.");
    }

    /**
     * Marks two questions as the same question in two mediums, so a student who
     * answers one is never served the other.
     */
    public function linkTranslation(Request $request, Question $question): JsonResponse
    {
        $data = $request->validate([
            'question_id' => ['required', 'integer', 'different:question', 'exists:questions,id'],
        ]);

        $twin = Question::query()->findOrFail($data['question_id']);

        if ($twin->medium === $question->medium) {
            return $this->fail(
                'Linked questions must be in different mediums.',
                422,
                errorCode: 'SAME_MEDIUM',
            );
        }

        $question->linkTranslation($twin);

        return $this->ok(
            new AdminQuestionResource($question->fresh(self::RELATIONS)),
            'Questions linked.',
        );
    }
}
