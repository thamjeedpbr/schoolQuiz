<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Actions\SaveQuestion;
use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Rules\ValidQuestionPayload;
use App\Support\Import\ImportResult;
use App\Support\Import\SpreadsheetReader;
use App\Support\QuestionRowAssembler;
use App\Support\Sanitizer;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Loads questions from a spreadsheet - how a set of LSS/USS past papers actually
 * gets into the bank.
 *
 * Expected columns:
 *
 *   medium         ml | en | any               "any" = served to both; blank = ml
 *   class          1-10                        required
 *   subject        subject code or name        required
 *   type           mcq | true_false | image_identify | match | fill_blank
 *   difficulty     easy | medium | hard
 *   question       the question text           required
 *   explanation    optional
 *   option_1 … option_6     the choices
 *   correct        which option(s) are right: "1", or "1,3" for multiple
 *   blanks         accepted answers for a fill-in-the-blank, comma separated
 *   pair_1 … pair_5         "left | right"
 *   exam           LSS | USS | …               optional tag
 *   group          any word shared by the two language versions of one question
 *   question_group the NAME of a set to put this question in    optional
 *   general        no to keep it out of the general feed        default yes
 *   level          level number this is pinned to              default any
 *   year, source                               optional
 *
 * `group` and `question_group` are different things and easy to confuse. `group`
 * pairs the Malayalam and English rows of ONE question so a child is never shown
 * both. `question_group` files the question under a named set - a comprehension
 * passage or a video - and matches on the set's name, which must already exist
 * and be in the same medium as the row.
 *
 * Everything imported lands as a DRAFT, whatever the sheet says. A bad batch must
 * never reach students before somebody has looked at it - and an editor, who
 * cannot publish through the form, must not be able to publish by spreadsheet.
 */
final class QuestionImporter
{
    /** @var array<int, int> class number => grade id */
    private array $grades = [];

    /** @var array<string, int> "category|normalised code or name" => subject id */
    private array $subjects = [];

    /** @var array<string, int> normalised code => exam category id */
    private array $examCategories = [];

    /** @var array<string, int> "category|medium|normalised name" => question group id */
    private array $questionGroups = [];

    /** @var array<string, int> "category|level number" => level id */
    private array $levels = [];

    /**
     * Rows that named a `group`, keyed by that value.
     *
     * @var array<string, list<array{question: Question, medium: string, row: int}>>
     */
    private array $groups = [];

    public function __construct(
        private readonly SpreadsheetReader $reader,
        private readonly SaveQuestion $save,
    ) {}

    /** Where a row with a blank `exam` column goes; null is the default category. */
    private ?int $blankCategory = null;

    /**
     * @param  int|null  $blankCategory  the exam category for rows that name none -
     *                                   the panel passes the one it is working on
     */
    public function import(string $path, ?int $blankCategory = null): ImportResult
    {
        $this->blankCategory = $blankCategory;
        $result = new ImportResult;
        $rows = $this->reader->read($path);

        // Before cacheLookups, which is what fills questionGroups.
        $this->questionGroups = [];
        $this->levels = [];
        $this->cacheLookups();
        $this->groups = [];

        foreach ($rows as ['row' => $number, 'data' => $data]) {
            try {
                $this->importRow($data, $result, $number);
            } catch (\Throwable $e) {
                $result->fail($number, $e->getMessage());
            }
        }

        $this->linkTranslationGroups($result);

        return $result;
    }

    /**
     * Ties the rows that share a `group` value into one translation group.
     *
     * Done after the whole sheet is read rather than row by row, because the two
     * halves of a pair are two rows and the second may be anywhere below the
     * first - or, in a sheet somebody sorted by subject, above it.
     *
     * Without this an imported Malayalam and English pair stay strangers, and a
     * child who switches medium is served the same question a second time - the
     * one thing translation groups exist to prevent.
     */
    private function linkTranslationGroups(ImportResult $result): void
    {
        foreach ($this->groups as $key => $entries) {
            if (count($entries) < 2) {
                continue;   // one row naming a group is not a pair, and not an error
            }

            $mediums = array_column($entries, 'medium');

            if (count($mediums) !== count(array_unique($mediums))) {
                // Two rows in the SAME medium cannot be translations of each
                // other, and linking them would retire a question the student
                // never saw.
                foreach ($entries as $entry) {
                    $result->fail(
                        $entry['row'],
                        "Group \"{$key}\" has more than one question in the same medium - a group is one question per language.",
                    );
                }

                continue;
            }

            $groupId = (string) Str::uuid();

            foreach ($entries as $entry) {
                $entry['question']->forceFill(['translation_group_id' => $groupId])->save();
            }
        }
    }

    /** @param array<string, string|null> $data */
    private function importRow(array $data, ImportResult $result, int $row): void
    {
        $type = QuestionType::tryFrom(mb_strtolower((string) ($data['type'] ?? 'mcq')))
            ?? throw new \RuntimeException("Unknown question type: {$data['type']}");

        // First: the subject, level and set are looked up inside the row's own
        // exam category, since each category has its own.
        $category = $this->examCategory($data);

        $attributes = [
            'medium' => $this->medium($data)?->value,
            'grade_id' => $this->grade($data),
            'subject_id' => $this->subject($data, $category),
            'exam_category_id' => $category,
            'type' => $type->value,
            'difficulty' => (Difficulty::tryFrom(mb_strtolower((string) ($data['difficulty'] ?? 'easy')))
                ?? Difficulty::Easy)->value,
            'body' => Sanitizer::text($data['question'] ?? $data['body'] ?? null)
                ?? throw new \RuntimeException('Missing question text.'),
            'explanation' => Sanitizer::text($data['explanation'] ?? null),
            'is_general' => $this->isGeneral($data),
            'level_id' => $this->levelId($data, $category),
            'year' => isset($data['year']) ? (int) $data['year'] : null,
            'source' => Sanitizer::text($data['source'] ?? null),
            // ALWAYS a draft, whatever the sheet says. Editors can upload
            // sheets, editors cannot publish - a status column that was honoured
            // would be publishing by spreadsheet.
            'status' => ContentStatus::Draft->value,
        ];

        if ($type->usesOptions()) {
            $attributes['options'] = $this->options($data);
        } else {
            $attributes['payload'] = $this->payload($type, $data);
        }

        // The same rules the admin form uses, so an import can never insert a
        // question the form would have rejected.
        $this->validate($type, $attributes);

        $existing = $this->findExisting($attributes);

        if ($existing !== null) {
            $this->save->update($existing, $attributes);
            $result->updated++;
            $this->rememberGroup($data, $existing, $attributes['medium'], $row);
            $this->attachToQuestionGroup($data, $existing, $attributes['medium']);

            return;
        }

        $question = $this->save->create($attributes);
        $result->created++;
        $this->rememberGroup($data, $question, $attributes['medium'], $row);
        $this->attachToQuestionGroup($data, $question, $attributes['medium']);
    }

    /**
     * Files a row under its `group` value, if it named one.
     *
     * The key is whatever the sheet says - "LEAP-YEAR", "q17", anything - so an
     * author pairs two rows by typing the same word twice rather than by knowing
     * a database id.
     *
     * @param  array<string, string|null>  $data
     */
    private function rememberGroup(array $data, Question $question, ?string $medium, int $row): void
    {
        $key = trim((string) ($data['group'] ?? $data['translation_group'] ?? ''));

        if ($key === '') {
            return;
        }

        // An "any medium" row is already both languages, so it has no twin to be
        // paired with - and pairing it would retire a question the student never
        // saw. Ignored rather than failed: the `group` code is very likely left
        // over from copying the row above.
        if ($medium === null) {
            return;
        }

        $this->groups[$key][] = ['question' => $question, 'medium' => $medium, 'row' => $row];
    }

    /**
     * @param  array<string, string|null>  $data
     * @return list<array{body: string, is_correct: bool, order: int}>
     */
    private function options(array $data): array
    {
        $correct = collect(explode(',', (string) ($data['correct'] ?? '')))
            ->map(static fn (string $v): int => (int) trim($v))
            ->filter()
            ->values()
            ->all();

        $bodies = [];

        for ($i = 1; $i <= 6; $i++) {
            $bodies[] = $data["option_{$i}"] ?? null;
        }

        return QuestionRowAssembler::options($bodies, $correct);
    }

    /**
     * @param  array<string, string|null>  $data
     * @return array<string, mixed>
     */
    private function payload(QuestionType $type, array $data): array
    {
        if ($type === QuestionType::FillBlank) {
            return QuestionRowAssembler::blanks(
                explode(',', (string) ($data['blanks'] ?? $data['answers'] ?? '')),
            );
        }

        $pairs = [];

        for ($i = 1; $i <= 5; $i++) {
            $raw = $data["pair_{$i}"] ?? null;

            if ($raw === null || ! str_contains($raw, '|')) {
                continue;
            }

            [$left, $right] = explode('|', $raw, 2);
            $pairs[] = ['left' => $left, 'right' => $right];
        }

        return QuestionRowAssembler::pairs($pairs);
    }

    /** @param array<string, mixed> $attributes */
    private function validate(QuestionType $type, array $attributes): void
    {
        $validator = Validator::make($attributes, [
            'payload' => ['nullable', 'array', new ValidQuestionPayload($type)],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            throw new \RuntimeException($validator->errors()->first());
        }
    }

    /**
     * Matches on body + medium + class, so re-importing a corrected sheet updates
     * rather than duplicating.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function findExisting(array $attributes): ?Question
    {
        return Question::query()
            ->where('medium', $attributes['medium'])
            ->where('grade_id', $attributes['grade_id'])
            ->where('body', $attributes['body'])
            ->first();
    }

    /** @param array<string, string|null> $data */
    private function medium(array $data): ?Medium
    {
        $value = mb_strtolower(trim((string) ($data['medium'] ?? 'ml')));

        /*
         * "any" has to be typed. A blank column keeps its old meaning of ml.
         *
         * Tempting to read blank as "any" - it matches `class` and `level`, where
         * blank means no limit - but the failures are not symmetrical. A blank
         * class shows a question to more children who can all still READ it; a
         * blank medium read as "any" would put Malayalam text in front of English
         * students. Hiding a row from half the bank is recoverable; showing a
         * child a question in a language they do not read is not.
         */
        if (in_array($value, ['any', 'both', 'all'], true)) {
            return null;
        }

        return Medium::tryFrom($value)
            ?? throw new \RuntimeException("Unknown medium: {$value}. Use ml, en, or any.");
    }

    /**
     * The class a question is pitched at, or null for "any class".
     *
     * A blank column is a deliberate answer here, not a missing one: general
     * knowledge and reasoning rows suit every child, and a spreadsheet of them
     * should not need a class typed into every line.
     *
     * @param  array<string, string|null>  $data
     */
    private function grade(array $data): ?int
    {
        $raw = trim((string) ($data['class'] ?? $data['grade'] ?? ''));

        if ($raw === '' || strcasecmp($raw, 'any') === 0 || strcasecmp($raw, 'all') === 0) {
            return null;
        }

        return $this->grades[(int) $raw]
            ?? throw new \RuntimeException("Unknown class: {$raw}. Leave it blank for any class.");
    }

    /** @param array<string, string|null> $data */
    private function subject(array $data, ?int $category): int
    {
        $key = $this->key($data['subject'] ?? null);

        return $this->subjects[$this->inCategory($category, $key)]
            ?? throw new \RuntimeException("Unknown subject: {$data['subject']}.");
    }

    /**
     * The row's exam category. Blank means the category the import was started
     * in (the panel's working one), else the default category; an unknown
     * code is an error - quietly reading a misspelt "PSC" as LSS would file the
     * row in the wrong world.
     *
     * @param  array<string, string|null>  $data
     */
    private function examCategory(array $data): ?int
    {
        $raw = $data['exam'] ?? $data['exam_category'] ?? null;
        $key = $this->key($raw);

        if ($key === null) {
            return $this->blankCategory;
        }

        return $this->examCategories[$key]
            ?? throw new \RuntimeException("Unknown exam category: {$raw}.");
    }

    /**
     * A lookup key inside one exam category. Rows with no category are the
     * default category's, the same reading the feed uses.
     */
    private function inCategory(?int $category, string|int|null $key): string
    {
        return ($category ?? ExamCategory::defaultId() ?? 0).'|'.$key;
    }

    private function cacheLookups(): void
    {
        foreach (Grade::query()->get() as $grade) {
            $this->grades[$grade->number] = $grade->id;
        }

        foreach (Subject::query()->get() as $subject) {
            $this->subjects[$this->inCategory($subject->exam_category_id, $this->key($subject->code))] = $subject->id;

            foreach (config('quiz.locales') as $locale) {
                $this->subjects[$this->inCategory($subject->exam_category_id, $this->key($subject->translate('name', $locale)))] ??= $subject->id;
            }
        }

        foreach (ExamCategory::query()->get() as $category) {
            $this->examCategories[$this->key($category->code)] = $category->id;
        }

        // Keyed by medium too: two sets may share a name across languages, and a
        // row must land in the one written in its own.
        foreach (QuestionGroup::query()->get() as $group) {
            $this->questionGroups[$this->inCategory($group->exam_category_id, $group->medium->value.'|'.$this->key($group->name))] = $group->id;
        }

        foreach (Level::query()->get() as $level) {
            $this->levels[$this->inCategory($level->exam_category_id, $level->level_number)] = $level->id;
        }
    }

    /**
     * The level a row pins itself to, by level NUMBER.
     *
     * By number rather than by title, because the number is what an editor sees
     * on the levels screen and what the curve is actually keyed on. An unknown
     * number is an error rather than a silent "any level": a question meant for
     * one level and quietly served to everybody is the wrong way to fail.
     *
     * @param  array<string, string|null>  $data
     */
    private function levelId(array $data, ?int $category): ?int
    {
        $value = trim((string) ($data['level'] ?? $data['level_number'] ?? ''));

        if ($value === '') {
            return null;
        }

        $id = $this->levels[$this->inCategory($category, (int) $value)] ?? null;

        if ($id === null) {
            throw new \RuntimeException("No level numbered \"{$value}\". Check the levels screen.");
        }

        return $id;
    }

    /**
     * Files the row under a named set, if it asked for one.
     *
     * Matched on name rather than id so an author types what they see on the
     * group screen. An unknown name is an ERROR, not a silent skip: a
     * comprehension question that quietly failed to join its passage would be
     * served on its own, which is the one thing `general` exists to prevent.
     *
     * @param  array<string, string|null>  $data
     */
    private function attachToQuestionGroup(array $data, Question $question, ?string $medium): void
    {
        $name = trim((string) ($data['question_group'] ?? $data['set'] ?? ''));

        if ($name === '') {
            return;
        }

        $key = $this->key($name);

        // A row with a language must find a set in that language. One with none
        // fits either, so it takes whichever set carries the name.
        $mediums = $medium === null ? [Medium::Malayalam->value, Medium::English->value] : [$medium];

        $id = null;

        foreach ($mediums as $candidate) {
            $id ??= $this->questionGroups[$this->inCategory($question->exam_category_id, $candidate.'|'.$key)] ?? null;
        }

        if ($id === null) {
            $where = $medium === null ? 'in any medium' : "in {$medium}";

            throw new \RuntimeException(
                "No question group called \"{$name}\" {$where}. Create it first, or check the spelling.",
            );
        }

        // syncWithoutDetaching: re-importing a corrected sheet must not drop the
        // question out of sets it was put in by hand.
        $question->groups()->syncWithoutDetaching([$id]);
    }

    /**
     * Whether the row said this question stands on its own in the feed.
     *
     * Absent means yes - every sheet written before sets existed is full of
     * ordinary questions, and they must keep behaving like ordinary questions.
     *
     * @param  array<string, string|null>  $data
     */
    private function isGeneral(array $data): bool
    {
        $value = $data['general'] ?? $data['is_general'] ?? null;

        if ($value === null || trim((string) $value) === '') {
            return true;
        }

        return ! in_array(
            mb_strtolower(trim((string) $value)),
            ['no', 'n', 'false', '0', 'group only', 'group_only'],
            true,
        );
    }

    private function key(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return str($value)->lower()->replaceMatches('/[^a-z0-9]/', '')->value();
    }
}
