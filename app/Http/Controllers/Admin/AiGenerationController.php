<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\SaveQuestion;
use App\Enums\AiBatchStatus;
use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Http\Requests\Admin\GenerateQuestionsRequest;
use App\Jobs\GenerateAiQuestions;
use App\Models\AiGenerationBatch;
use App\Models\AiModel;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Subject;
use App\Models\Topic;
use App\Rules\ValidQuestionPayload;
use App\Support\AdminCategory;
use App\Support\Sanitizer;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Generate questions with AI: ask, wait, review, confirm.
 *
 * Access mirrors the Excel import - anyone who may create questions may
 * generate drafts (QuestionPolicy::create), and nothing here can publish:
 * every confirmed question lands as a DRAFT for the usual review workflow.
 */
final class AiGenerationController extends AdminController
{
    /** The generate screen. */
    public function form(): View
    {
        $this->authorize('create', Question::class);

        return $this->view('ai.generate', [
            // Only active models can be generated with...
            'models' => AiModel::query()->active()->orderBy('name')->get(),
            // ...but the registry card an administrator manages from here has to
            // show the switched-off ones too, or a model cannot be found again
            // once it is deactivated.
            'registry' => AiModel::query()->orderBy('name')->get(),
            'defaultModel' => AiModel::default(),
            'recent' => AiGenerationBatch::query()
                ->with(['model', 'subject'])
                ->latest()
                ->limit(5)
                ->get(),
            ...$this->formData(),
        ]);
    }

    public function store(GenerateQuestionsRequest $request): RedirectResponse
    {
        $this->authorize('create', Question::class);

        $batch = AiGenerationBatch::query()->create([
            ...$request->validated(),
            'requested_by' => $request->user()->id,
            'status' => AiBatchStatus::Pending,
        ]);

        GenerateAiQuestions::dispatch($batch->id);

        return redirect()
            ->route('admin.ai.batches.show', $batch)
            ->with('status', 'Generating… this page refreshes itself when the questions are ready.');
    }

    /** The preview - polls while running, reviews when ready. */
    public function show(AiGenerationBatch $batch): View
    {
        $this->authorize('create', Question::class);

        return $this->view('ai.batch', [
            'batch' => $batch->load(['model', 'requester', 'grade', 'subject', 'topic', 'examCategory']),
        ]);
    }

    /** What the batch page polls: nothing but the status. */
    public function status(AiGenerationBatch $batch): JsonResponse
    {
        $this->authorize('create', Question::class);

        return response()->json(['status' => $batch->status->value]);
    }

    /**
     * Save the ticked drafts into the bank - as drafts, through the same
     * SaveQuestion the form and the importer use. All or nothing: one invalid
     * edit rolls back the lot, so a half-confirmed batch cannot exist.
     */
    public function confirm(Request $request, AiGenerationBatch $batch): RedirectResponse
    {
        $this->authorize('create', Question::class);

        abort_unless($batch->status->isReviewable(), 400, 'This batch is not awaiting review.');

        $input = $request->validate([
            'selected' => ['required', 'array', 'min:1'],
            'selected.*' => ['string'],
            'edits' => ['nullable', 'array'],
        ]);

        $drafts = collect($batch->drafts ?? [])
            ->filter(fn (array $draft): bool => in_array($draft['key'], $input['selected'], true))
            ->map(fn (array $draft): array => $this->applyEdits($draft, $input['edits'][$draft['key']] ?? []))
            ->values();

        if ($drafts->isEmpty()) {
            return back()->withErrors(['selected' => 'None of the ticked questions exist in this batch.']);
        }

        $problems = [];

        foreach ($drafts as $draft) {
            if (($error = $this->validateDraft($draft)) !== null) {
                $problems[] = "{$draft['key']}: {$error}";
            }
        }

        if ($problems !== []) {
            return back()->withErrors(['selected' => $problems]);
        }

        $save = app(SaveQuestion::class);
        $userId = $request->user()->id;

        $ids = DB::transaction(function () use ($drafts, $batch, $save, $userId): array {
            $ids = [];
            $groups = [];

            foreach ($drafts as $draft) {
                $question = $save->create([
                    ...collect($draft)->except(['key', 'pair', 'problem'])->all(),
                    // Always a draft - generating and publishing are different decisions.
                    'status' => ContentStatus::Draft->value,
                ], $userId);

                $ids[] = $question->id;

                if ($draft['pair'] !== null) {
                    $groups[$draft['pair']][] = $question;
                }
            }

            // Both halves of a language pair confirmed together → born linked.
            foreach ($groups as $questions) {
                if (count($questions) > 1) {
                    $groupId = SaveQuestion::newTranslationGroup();

                    foreach ($questions as $question) {
                        $question->forceFill(['translation_group_id' => $groupId])->save();
                    }
                }
            }

            $batch->forceFill([
                'status' => AiBatchStatus::Confirmed,
                'confirmed_question_ids' => $ids,
            ])->save();

            return $ids;
        });

        return redirect()
            ->route('admin.questions.index', ['status' => ContentStatus::Draft->value])
            ->with('status', count($ids).' questions added to the bank as drafts. Publish them when they are ready.');
    }

    /** Nothing from this batch enters the bank. The row stays, as history. */
    public function destroy(AiGenerationBatch $batch): RedirectResponse
    {
        $this->authorize('create', Question::class);

        abort_unless($batch->status->isReviewable() || $batch->status === AiBatchStatus::Failed, 400);

        $batch->forceFill(['status' => AiBatchStatus::Discarded])->save();

        return $this->done('admin.ai.generate', 'Batch discarded - nothing was added to the bank.');
    }

    /** Every batch ever run: who, what, cost, outcome. */
    public function index(): View
    {
        $this->authorize('create', Question::class);

        return $this->view('ai.index', [
            'batches' => AiGenerationBatch::query()
                ->with(['model', 'requester', 'subject', 'grade'])
                ->latest()
                ->paginate(25),
        ]);
    }

    /**
     * The reviewer may fix wording in the preview without regenerating. Only
     * text is editable - which option is correct stays as generated.
     *
     * @param  array<string, mixed>  $draft
     * @param  array<string, mixed>  $edits
     * @return array<string, mixed>
     */
    private function applyEdits(array $draft, array $edits): array
    {
        if (is_string($edits['body'] ?? null)) {
            $draft['body'] = Sanitizer::text($edits['body']) ?? $draft['body'];
        }

        if (array_key_exists('explanation', $edits) && (is_string($edits['explanation']) || $edits['explanation'] === null)) {
            $draft['explanation'] = Sanitizer::text($edits['explanation']);
        }

        if (isset($draft['options']) && is_array($edits['options'] ?? null)) {
            foreach ($draft['options'] as $index => $option) {
                $body = Sanitizer::text($edits['options'][$index] ?? null);

                if ($body !== null) {
                    $draft['options'][$index]['body'] = $body;
                }
            }
        }

        // Fill-in-the-blank accepted answers, edited as one comma-separated line.
        if (isset($draft['payload']['blanks']) && is_string($edits['answers'] ?? null)) {
            $accepted = collect(explode(',', $edits['answers']))
                ->map(static fn (string $v): string => trim($v))
                ->filter()
                ->values()
                ->all();

            if ($accepted !== []) {
                $draft['payload']['blanks'][0]['accepted'] = $accepted;
            }
        }

        return $draft;
    }

    /** The same gate as everywhere else, run once more over the edited draft. */
    /** @param array<string, mixed> $draft */
    private function validateDraft(array $draft): ?string
    {
        $type = QuestionType::tryFrom((string) ($draft['type'] ?? ''));

        if ($type === null) {
            return 'Unknown question type.';
        }

        $validator = Validator::make($draft, [
            'body' => ['required', 'string', 'max:2000'],
            'payload' => ['nullable', 'array', new ValidQuestionPayload($type)],
        ]);

        if ($validator->fails()) {
            return $validator->errors()->first();
        }

        if ($type->usesOptions()) {
            $options = $draft['options'] ?? null;

            if (! is_array($options) || count($options) < 2) {
                return 'The options are incomplete.';
            }

            $hasCorrect = false;

            foreach ($options as $option) {
                if (! is_array($option) || trim((string) ($option['body'] ?? '')) === '') {
                    return 'An option is blank.';
                }

                $hasCorrect = $hasCorrect || ($option['is_correct'] ?? false) === true;
            }

            if (! $hasCorrect) {
                return 'The options are incomplete.';
            }
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function formData(): array
    {
        return [
            'grades' => Grade::query()->active()->orderBy('number')->pluck('number', 'id')
                ->map(fn (int $n): string => "Class {$n}")->all(),
            // The working category's: a batch generates into one track.
            'subjects' => Subject::query()->inExamCategory(AdminCategory::id())->active()->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [$s->id => $s->translate('name')])->all(),
            'topics' => Topic::query()->inExamCategory(AdminCategory::id())->active()->ordered()->get()
                ->mapWithKeys(fn (Topic $t): array => [$t->id => $t->translate('name')])->all(),
            'formCategory' => AdminCategory::current(),
            'types' => array_diff_key(QuestionType::options(), [QuestionType::ImageIdentify->value => true]),
            'difficulties' => Difficulty::options(),
            'mediums' => Medium::options(),
        ];
    }
}
