<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Models\AiGenerationBatch;
use App\Models\AiModel;
use App\Models\Question;
use App\Rules\ValidQuestionPayload;
use App\Support\QuestionPromptContext;
use App\Support\QuestionRowAssembler;
use App\Support\Sanitizer;
use Illuminate\Support\Facades\Validator;

/**
 * Asks a model for questions and turns the reply into reviewable drafts.
 *
 * Everything about the request is data from the batch row - the class, subject,
 * languages, the administrator's own instructions - and everything in the reply
 * goes through the SAME validation gate the Excel importer uses. A draft that
 * fails is kept and shown with its problem, never silently dropped: the
 * reviewer should see what the model actually did.
 *
 * The generator never saves a Question. It produces draft arrays; a human
 * confirms them into the bank.
 */
final class QuestionGenerator
{
    public function __construct(private readonly DriverFactory $drivers) {}

    /**
     * Generate one chunk of questions for a batch.
     *
     * @param  int  $count  how many questions to ask for in this call
     * @param  int  $startIndex  first question number, so keys stay unique across chunks
     * @return array{drafts: list<array<string, mixed>>, prompt_tokens: int, completion_tokens: int}
     */
    public function generate(AiGenerationBatch $batch, int $count, int $startIndex): array
    {
        $batch->loadMissing(['model', 'grade', 'subject', 'topic', 'examCategory']);

        $completion = $this->drivers->for($batch->model->provider)->generate(
            $batch->model,
            $this->systemPrompt($batch),
            $this->userPrompt($batch, $count),
        );

        $drafts = [];

        foreach ($this->parse($completion->text) as $i => $item) {
            $drafts = [...$drafts, ...$this->drafts($batch, $item, $startIndex + $i)];
        }

        return [
            'drafts' => $drafts,
            'prompt_tokens' => $completion->promptTokens,
            'completion_tokens' => $completion->completionTokens,
        ];
    }

    /**
     * The cheapest possible round trip - the "test connection" button.
     *
     * @throws \RuntimeException when the key, model id or network is wrong
     */
    public function testConnection(AiModel $model): void
    {
        $this->drivers->for($model->provider)->generate(
            $model,
            'You are a connection test.',
            'Reply with the JSON object {"ok": true} and nothing else.',
        );
    }

    // ── Prompts ─────────────────────────────────────────────────────────

    private function systemPrompt(AiGenerationBatch $batch): string
    {
        // The framing is shared with the copy-and-paste prompt builder; only the
        // output format below is ours.
        return implode("\n", [
            ...QuestionPromptContext::lines(
                subject: $batch->subject,
                difficulty: $batch->difficulty,
                mediums: $batch->mediums,
                grade: $batch->grade,
                topic: $batch->topic,
                examCategory: $batch->examCategory,
            ),
            'Reply with STRICT JSON only - no markdown fences, no commentary.',
        ]);
    }

    private function userPrompt(AiGenerationBatch $batch, int $count): string
    {
        $type = QuestionType::from($batch->type);

        $parts = [
            "Write {$count} {$type->label()} questions.",
            $this->schema($type, $batch->mediums),
        ];

        if ($batch->year !== null || $batch->source !== null) {
            $parts[] = 'Model them on: '.trim(($batch->source ?? '').' '.($batch->year ?? '')).'.';
        }

        if ($batch->instructions !== null) {
            $parts[] = "Additional instructions from the editor:\n{$batch->instructions}";
        }

        $samples = $this->samples($batch);

        if ($samples !== '') {
            $parts[] = "Existing questions from our bank, for style and level (do NOT repeat them):\n{$samples}";
        }

        return implode("\n\n", $parts);
    }

    /**
     * The exact JSON shape asked for, per type. Bilingual runs carry both
     * languages inside ONE object so the pair is born linked; option order and
     * the `correct` indexes are shared across languages.
     *
     * @param  list<string>  $mediums
     */
    private function schema(QuestionType $type, array $mediums): string
    {
        $perLanguage = match (true) {
            $type === QuestionType::FillBlank => '{"question": "text with the blank written as ______", "explanation": "why", "answers": ["every accepted answer"]}',
            $type === QuestionType::Match => '{"question": "the instruction line", "explanation": "why", "pairs": [{"left": "…", "right": "…"}, {"left": "…", "right": "…"}, {"left": "…", "right": "…"}]}',
            $type === QuestionType::TrueFalse => '{"question": "the statement", "explanation": "why", "options": ["True", "False"]}',
            default => '{"question": "…", "explanation": "why the answer is right", "options": ["…", "…", "…", "…"]}',
        };

        $languageKeys = collect($mediums)
            ->map(static fn (string $m): string => "\"{$m}\": {$perLanguage}")
            ->implode(', ');

        $item = $type->usesOptions()
            ? "{\"correct\": [1], {$languageKeys}}"
            : "{{$languageKeys}}";

        $notes = [
            'Return: {"questions": ['.$item.', …]}',
        ];

        if ($type->usesOptions()) {
            $notes[] = '"correct" holds the 1-based position(s) of the right option, identical across languages - option N in one language must translate option N in the other.';
        }

        if (count($mediums) > 1) {
            $notes[] = 'Each object holds the SAME question in every language, properly translated - not different questions.';
        }

        return implode("\n", $notes);
    }

    /** A few real bank questions matching the filters, so new ones read like them. */
    private function samples(AiGenerationBatch $batch): string
    {
        $questions = Question::query()
            ->servable()
            ->with('options')
            ->where('subject_id', $batch->subject_id)
            ->where('type', $batch->type)
            ->whereIn('medium', $batch->mediums)
            ->when($batch->grade_id !== null, fn ($q) => $q->where('grade_id', $batch->grade_id))
            ->inRandomOrder()
            ->limit((int) config('quiz.ai.sample_questions'))
            ->get();

        return $questions
            ->map(static function (Question $question): string {
                $options = $question->options
                    ->map(static fn ($o): string => ($o->is_correct ? '✓ ' : '').$o->body)
                    ->implode(' | ');

                return '- '.$question->body.($options !== '' ? "  [{$options}]" : '');
            })
            ->implode("\n");
    }

    // ── Parsing the reply ───────────────────────────────────────────────

    /**
     * Defensive: strips markdown fences, accepts a bare array or the asked-for
     * {"questions": []} wrapper.
     *
     * @return list<array<string, mixed>>
     */
    private function parse(string $text): array
    {
        $text = trim($text);

        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```[a-z]*\s*|\s*```$/i', '', $text) ?? $text;
        }

        try {
            $decoded = json_decode(trim($text), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException("The model did not return valid JSON: {$e->getMessage()}");
        }

        $questions = is_array($decoded) && array_is_list($decoded)
            ? $decoded
            : ($decoded['questions'] ?? null);

        if (! is_array($questions) || $questions === []) {
            throw new \RuntimeException('The model returned JSON without a "questions" list.');
        }

        return array_values(array_filter($questions, is_array(...)));
    }

    // ── Draft building ──────────────────────────────────────────────────

    /**
     * One reply item → one draft per requested language, sharing a `pair` key
     * that becomes the translation_group_id when both halves are confirmed.
     *
     * @param  array<string, mixed>  $item
     * @return list<array<string, mixed>>
     */
    private function drafts(AiGenerationBatch $batch, array $item, int $number): array
    {
        $drafts = [];

        foreach ($batch->mediums as $medium) {
            $drafts[] = $this->draft($batch, $item, $medium, $number);
        }

        return $drafts;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function draft(AiGenerationBatch $batch, array $item, string $medium, int $number): array
    {
        $type = QuestionType::from($batch->type);
        $languages = count($batch->mediums) > 1;

        $draft = [
            'key' => "q{$number}-{$medium}",
            'pair' => $languages ? "q{$number}" : null,
            'problem' => null,
            'medium' => $medium,
            'grade_id' => $batch->grade_id,
            'subject_id' => $batch->subject_id,
            'topic_id' => $batch->topic_id,
            'exam_category_id' => $batch->exam_category_id,
            'type' => $batch->type,
            'difficulty' => $batch->difficulty,
            'body' => null,
            'explanation' => null,
            'year' => $batch->year,
            'source' => $batch->source ?? 'AI generated',
        ];

        try {
            /** @var array<string, mixed> $translation */
            $translation = is_array($item[$medium] ?? null)
                ? $item[$medium]
                : throw new \RuntimeException("The reply is missing the \"{$medium}\" version.");

            $draft['body'] = Sanitizer::text(self::string($translation, 'question'))
                ?? throw new \RuntimeException('The reply has no question text.');
            $draft['explanation'] = Sanitizer::text(self::string($translation, 'explanation'));

            if ($type->usesOptions()) {
                $draft['options'] = QuestionRowAssembler::options(
                    array_map(strval(...), array_values((array) ($translation['options'] ?? []))),
                    array_map(intval(...), array_values((array) ($item['correct'] ?? []))),
                );
            } elseif ($type === QuestionType::FillBlank) {
                $draft['payload'] = QuestionRowAssembler::blanks(
                    array_map(strval(...), array_values((array) ($translation['answers'] ?? []))),
                );
            } else {
                $draft['payload'] = QuestionRowAssembler::pairs(
                    array_values(array_filter((array) ($translation['pairs'] ?? []), is_array(...))),
                );
            }

            $this->validate($type, $draft);

            if ($this->duplicates($draft)) {
                $draft['problem'] = 'Already in the bank - a question with this exact text exists for this class and language.';
            }
        } catch (\Throwable $e) {
            $draft['problem'] = $e->getMessage();
        }

        return $draft;
    }

    /** @param array<string, mixed> $data */
    private static function string(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    /** The same gate the importer and the admin form use. */
    /** @param array<string, mixed> $draft */
    private function validate(QuestionType $type, array $draft): void
    {
        $validator = Validator::make($draft, [
            'payload' => ['nullable', 'array', new ValidQuestionPayload($type)],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        if ($validator->fails()) {
            throw new \RuntimeException($validator->errors()->first());
        }
    }

    /** @param array<string, mixed> $draft */
    private function duplicates(array $draft): bool
    {
        return Question::query()
            ->where('medium', $draft['medium'])
            ->where('grade_id', $draft['grade_id'])
            ->where('body', $draft['body'])
            ->exists();
    }
}
