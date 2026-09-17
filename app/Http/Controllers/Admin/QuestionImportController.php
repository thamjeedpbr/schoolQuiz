<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Exports\QuestionTemplateExport;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Models\Topic;
use App\Services\Import\ImportPromptBuilder;
use App\Services\Import\QuestionImporter;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Bulk-adding questions from a spreadsheet, inside the panel.
 *
 * The console command (`questions:import`) stays for whoever has shell access;
 * this is the same importer behind an upload form, because the person holding a
 * folder of past papers is an editor with a browser, not a terminal.
 *
 * Content editors may use it - importing is writing questions, and everything
 * imported lands as a DRAFT whatever the sheet says, so nothing reaches a
 * student without the publish step an editor does not have.
 */
final class QuestionImportController extends AdminController
{
    public function form(): View
    {
        $this->authorize('create', Question::class);

        return $this->view('questions.import', [
            'subjectCodes' => Subject::query()->active()->ordered()->get()
                ->map(fn (Subject $s): string => $s->code.' — '.$s->translate('name'))
                ->all(),
        ]);
    }

    public function store(Request $request, QuestionImporter $importer): RedirectResponse
    {
        $this->authorize('create', Question::class);

        $request->validate([
            'file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:10240'],
        ]);

        // Stored with its real extension before reading: the spreadsheet reader
        // picks its parser from the extension, and PHP's upload tmp file has none.
        $file = $request->file('file');
        $path = $file->storeAs(
            'imports',
            uniqid('questions_').'.'.$file->getClientOriginalExtension(),
            'local',
        );

        try {
            $result = $importer->import(Storage::disk('local')->path($path));
        } finally {
            // The upload is not an archive. Keeping every sheet ever uploaded is
            // how a disk fills up three months after everyone forgot this exists.
            Storage::disk('local')->delete($path);
        }

        return redirect()
            ->route('admin.questions.import.form')
            ->with('import_summary', $result->summary())
            ->with('import_errors', $result->errors)
            ->with('import_imported', $result->total());
    }

    /**
     * Build a prompt to paste into ChatGPT, Gemini or anything else, and get a
     * table back that pastes straight into the import sheet.
     *
     * The route for an editor with no API key - or one whose free quota ran out
     * mid-afternoon - so the AI path does not depend on the panel holding a
     * working key. GET with query parameters: the whole screen is shareable and
     * bookmarkable, and re-running it with one field changed is a normal link.
     */
    public function prompt(Request $request, ImportPromptBuilder $builder): View
    {
        $this->authorize('create', Question::class);

        $validated = $request->validate([
            'count' => ['nullable', 'integer', 'min:1', 'max:100'],
            'type' => ['nullable', Rule::enum(QuestionType::class)->except(QuestionType::ImageIdentify)],
            'difficulty' => ['nullable', Rule::enum(Difficulty::class)],
            'mediums' => ['nullable', 'array', 'min:1'],
            'mediums.*' => [Rule::enum(Medium::class)],
            'grade_id' => ['nullable', 'integer', 'exists:grades,id'],
            'subject_id' => ['nullable', 'integer', 'exists:subjects,id'],
            'topic_id' => ['nullable', 'integer', 'exists:topics,id'],
            'exam_category_id' => ['nullable', 'integer', 'exists:exam_categories,id'],
            'question_group_id' => ['nullable', 'integer', 'exists:question_groups,id'],
            'level_id' => ['nullable', 'integer', 'exists:levels,id'],
            'year' => ['nullable', 'integer', 'min:1990', 'max:'.(now()->year + 1)],
            'source' => ['nullable', 'string', 'max:150'],
            'instructions' => ['nullable', 'string', 'max:2000'],
            'output' => ['nullable', Rule::in([ImportPromptBuilder::OUTPUT_FILE, ImportPromptBuilder::OUTPUT_TABLE])],
        ]);

        $subject = isset($validated['subject_id'])
            ? Subject::query()->find($validated['subject_id'])
            : Subject::query()->active()->ordered()->first();

        // No subjects at all is a fresh install, not a user error - the form
        // renders and says so rather than blowing up on a null.
        // Cast by hand: everything off a query string is a string, and the
        // `integer` rule validates without converting.
        $prompt = $subject === null ? null : $builder->build(
            count: (int) ($validated['count'] ?? 20),
            type: QuestionType::from($validated['type'] ?? QuestionType::Mcq->value),
            difficulty: $validated['difficulty'] ?? Difficulty::Easy->value,
            mediums: $validated['mediums'] ?? [Medium::Malayalam->value],
            subject: $subject,
            grade: isset($validated['grade_id']) ? Grade::query()->find($validated['grade_id']) : null,
            topic: isset($validated['topic_id']) ? Topic::query()->find($validated['topic_id']) : null,
            examCategory: isset($validated['exam_category_id'])
                ? ExamCategory::query()->find($validated['exam_category_id'])
                : null,
            year: isset($validated['year']) ? (int) $validated['year'] : null,
            source: $validated['source'] ?? null,
            instructions: $validated['instructions'] ?? null,
            // Picking a set puts its passage in the prompt and pins the two
            // columns that file the answers back under it.
            questionGroup: isset($validated['question_group_id'])
                ? QuestionGroup::query()->find($validated['question_group_id'])
                : null,
            level: isset($validated['level_id'])
                ? Level::query()->find($validated['level_id'])
                : null,
            output: $validated['output'] ?? ImportPromptBuilder::OUTPUT_FILE,
        );

        return $this->view('questions.import-prompt', [
            'prompt' => $prompt,
            'selectedSubject' => $subject,
            'grades' => Grade::query()->active()->orderBy('number')->pluck('number', 'id')
                ->map(fn (int $n): string => "Class {$n}")->all(),
            'subjects' => Subject::query()->active()->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [$s->id => $s->translate('name')])->all(),
            'topics' => Topic::query()->active()->ordered()->get()
                ->mapWithKeys(fn (Topic $t): array => [$t->id => $t->translate('name')])->all(),
            'examCategories' => ExamCategory::query()->active()->ordered()->get()
                ->mapWithKeys(fn (ExamCategory $c): array => [$c->id => $c->code])->all(),
            'levels' => Level::query()->orderBy('level_number')->get()
                ->mapWithKeys(function (Level $l): array {
                    $title = $l->translate('title');

                    return [$l->id => $title === null || $title === ''
                        ? "Level {$l->level_number}"
                        : "Level {$l->level_number} · {$title}"];
                })->all(),
            'questionGroups' => QuestionGroup::query()->ordered()->get()
                ->mapWithKeys(fn (QuestionGroup $g): array => [
                    $g->id => "{$g->name} · {$g->medium->label()}",
                ])->all(),
            // Image identification is left out for the same reason as the API
            // generator: nothing can produce the picture.
            'types' => collect(QuestionType::options())->except(QuestionType::ImageIdentify->value)->all(),
            'difficulties' => Difficulty::options(),
            'mediums' => Medium::options(),
            'outputs' => [
                ImportPromptBuilder::OUTPUT_FILE => 'An Excel file to download (ChatGPT, Claude)',
                ImportPromptBuilder::OUTPUT_TABLE => 'A table to copy and paste (Gemini, others)',
            ],
            'output' => $validated['output'] ?? ImportPromptBuilder::OUTPUT_FILE,
        ]);
    }

    public function template(): BinaryFileResponse
    {
        $this->authorize('create', Question::class);

        return Excel::download(new QuestionTemplateExport, 'question-import-template.xlsx');
    }
}
