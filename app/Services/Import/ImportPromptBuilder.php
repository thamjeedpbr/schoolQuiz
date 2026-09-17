<?php

declare(strict_types=1);

namespace App\Services\Import;

use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Models\Topic;
use App\Support\QuestionPromptContext;

/**
 * Writes a prompt an editor pastes into ChatGPT, Gemini or anything else, and
 * gets back a table they can paste straight into the import sheet.
 *
 * The third route into the bank for anyone without an API key - which, given
 * free tiers run out, is most people most of the time. Same framing as the API
 * generator (QuestionPromptContext), different output format.
 *
 * Two decisions carry this:
 *
 * 1. **Tab-separated, not comma-separated.** A pasted TSV block lands in
 *    separate columns in Excel and Google Sheets with no import dialog; CSV
 *    lands in one column. It also survives the commas that live *inside* our
 *    cells - the `blanks` column is a comma-separated list of accepted answers,
 *    which would tear a CSV row apart.
 *
 * 2. **Only the columns this question type needs.** The reader matches headers
 *    by name and ignores position and absences, so a match question's prompt
 *    never mentions `option_1`. Fewer columns is dramatically fewer chances for
 *    a model to lose count of its tabs, which is the one way this can silently
 *    produce a wrong sheet rather than a rejected one.
 */
final class ImportPromptBuilder
{
    /** What an LSS/USS paper actually looks like. */
    private const MCQ_OPTIONS = 4;

    private const MATCH_PAIRS = 3;

    /** The model builds a real .xlsx and hands it back - ChatGPT, Claude. */
    public const OUTPUT_FILE = 'xlsx';

    /** The model replies with a pasteable table - for chats that cannot make files. */
    public const OUTPUT_TABLE = 'table';

    /** @param list<string> $mediums */
    public function build(
        int $count,
        QuestionType $type,
        string $difficulty,
        array $mediums,
        Subject $subject,
        ?Grade $grade = null,
        ?Topic $topic = null,
        ?ExamCategory $examCategory = null,
        ?int $year = null,
        ?string $source = null,
        ?string $instructions = null,
        ?QuestionGroup $questionGroup = null,
        ?Level $level = null,
        string $output = self::OUTPUT_FILE,
    ): string {
        $bilingual = count($mediums) > 1;
        $columns = $this->columns($type, $bilingual, $examCategory, $year, $source, $questionGroup, $level);

        $parts = [
            implode("\n", QuestionPromptContext::lines(
                subject: $subject,
                difficulty: $difficulty,
                mediums: $mediums,
                grade: $grade,
                topic: $topic,
                examCategory: $examCategory,
            )),

            "Write {$count} questions of this type: {$type->label()}.",
        ];

        /*
         * A set changes the job entirely: the questions must be answerable ONLY
         * from the material below, which is the whole point of a comprehension
         * set. So the passage goes in the prompt, and the instruction is explicit
         * that outside knowledge is not allowed - a model left to itself writes
         * general-knowledge questions that happen to mention the topic.
         */
        if ($questionGroup !== null) {
            $parts[] = $this->setBrief($questionGroup);
        }

        if ($year !== null || $source !== null) {
            $parts[] = 'Model them on: '.trim(($source ?? '').' '.($year ?? '')).'.';
        }

        if ($instructions !== null && trim($instructions) !== '') {
            $parts[] = "Extra instructions:\n".trim($instructions);
        }

        $parts[] = $output === self::OUTPUT_TABLE
            ? $this->outputFormat($count, $columns, $bilingual)
            : $this->fileFormat($count, $columns, $bilingual, $subject);
        $parts[] = $this->columnGuide($type, $columns, $subject, $grade, $difficulty, $examCategory, $year, $source, $mediums, $questionGroup, $level);
        $parts[] = $this->example($type, $columns, $subject, $grade, $difficulty, $examCategory, $year, $source, $bilingual, $mediums, $questionGroup, $level, $output);

        return implode("\n\n", $parts);
    }

    /**
     * The header row for this request - and the whole reason a 24-column
     * template is not pasted into the prompt.
     *
     * @return list<string>
     */
    private function columns(
        QuestionType $type,
        bool $bilingual,
        ?ExamCategory $examCategory,
        ?int $year,
        ?string $source,
        ?QuestionGroup $questionGroup = null,
        ?Level $level = null,
    ): array {
        $columns = ['medium', 'class', 'subject', 'type', 'difficulty', 'question', 'explanation'];

        if ($type->usesOptions()) {
            $options = $type === QuestionType::TrueFalse ? 2 : self::MCQ_OPTIONS;

            for ($i = 1; $i <= $options; $i++) {
                $columns[] = "option_{$i}";
            }

            $columns[] = 'correct';
        } elseif ($type === QuestionType::FillBlank) {
            $columns[] = 'blanks';
        } else {
            for ($i = 1; $i <= self::MATCH_PAIRS; $i++) {
                $columns[] = "pair_{$i}";
            }
        }

        if ($bilingual) {
            $columns[] = 'group';
        }

        // Set membership, and the flag that keeps these out of the ordinary
        // feed. Both only appear when a set was chosen - there is nothing for
        // the model to put in them otherwise.
        if ($questionGroup !== null) {
            $columns[] = 'question_group';
            $columns[] = 'general';
        }

        // Only when a level was chosen - there is nothing for the model to put
        // in it otherwise, and a stray value would pin content by accident.
        if ($level !== null) {
            $columns[] = 'level';
        }

        if ($examCategory !== null) {
            $columns[] = 'exam';
        }

        if ($year !== null) {
            $columns[] = 'year';
        }

        if ($source !== null) {
            $columns[] = 'source';
        }

        return $columns;
    }

    /**
     * The material the questions must be built from, when a set was chosen.
     *
     * The passage is quoted in full rather than summarised: a question written
     * from a summary asks about something the child never read, which is the
     * exact failure a comprehension set exists to avoid. A video set has no text
     * to give, so it says so and leans on the title and the instructions box.
     */
    private function setBrief(QuestionGroup $group): string
    {
        $lines = [
            '=== THE MATERIAL ===',
            '',
            "These questions belong to a set called \"{$group->name}\".",
            'Every question must be answerable from the material below and from '
                .'NOTHING else - no outside general knowledge, no facts a reader '
                .'would have to already know. A child answers these having just '
                .'read or watched it.',
        ];

        if ($group->description !== null && trim($group->description) !== '') {
            $lines[] = '';
            $lines[] = 'What the set is about: '.trim($group->description);
        }

        if ($group->reference_text !== null && trim($group->reference_text) !== '') {
            $lines[] = '';
            $lines[] = 'The passage, in full:';
            $lines[] = '"""';
            $lines[] = trim($group->reference_text);
            $lines[] = '"""';
        } elseif ($group->video_url !== null) {
            $lines[] = '';
            $lines[] = 'This set is a video, so there is no passage here: '.$group->video_url;
            $lines[] = 'Describe what it covers in the extra instructions above, or '
                .'write the questions yourself once you have watched it.';
        }

        return implode("\n", $lines);
    }

    /**
     * Asks for the spreadsheet itself, shaped like the downloadable template.
     *
     * Same header names and the same one-row-per-question layout, so the file
     * goes straight onto the import screen with nobody pasting anything. The
     * rules below are the ways a model-built workbook actually goes wrong: a
     * title row above the header, the questions on a second sheet (the reader
     * only opens the first), and `1,3` stored as a number.
     *
     * The table format stays as the fallback, spelled out in full, because a
     * chat with no file tool otherwise replies with an apology and nothing.
     *
     * @param  list<string>  $columns
     */
    private function fileFormat(int $count, array $columns, bool $bilingual, Subject $subject): string
    {
        $rows = $bilingual ? $count * 2 : $count;
        $last = $this->columnLetter(count($columns));

        $header = collect($columns)
            ->map(fn (string $c, int $i): string => '  '.$this->columnLetter($i + 1).'1 = '.$c)
            ->all();

        return implode("\n", [
            '=== OUTPUT FORMAT - follow exactly ===',
            '',
            'Create a real Excel file (.xlsx) and give it to me as a download. It is uploaded '
                .'unchanged into an importer, so its shape matters more than its looks.',
            '',
            'Name it: questions-'.mb_strtolower($subject->code).'.xlsx',
            '',
            'The workbook:',
            '- Exactly ONE worksheet. The questions go on the first sheet - nothing else is read.',
            "- Row 1 is the header, columns A to {$last}, with exactly these names, lowercase, one per cell:",
            ...$header,
            $bilingual
                ? "- Rows 2 onward: one row per question per language - {$count} questions = {$rows} rows, no more, no fewer."
                : "- Rows 2 onward: one question per row - exactly {$rows} rows.",
            '- No title row, no blank rows, no notes, no totals, no merged cells, no formulas.',
            '- Store every cell as plain text, so 1,3 stays 1,3 and never becomes a number or a date.',
            '- Leave a cell empty if it does not apply. Never put a line break inside a cell.',
            '',
            'Before sending, open the file again and check: the header matches the list above, '
                ."there are {$rows} data rows, and every answer key points at an option that is filled in.",
            '',
            'In the chat, reply with the download link and one line saying how many rows it has. '
                .'Do not also paste the questions as text.',
            '',
            'If you cannot create files, reply instead with a tab-separated table and nothing else: '
                .'the same header as the first line, then one line per row, with a real TAB between cells.',
        ]);
    }

    /** 1 => A, 27 => AA. */
    private function columnLetter(int $n): string
    {
        $letter = '';

        while ($n > 0) {
            $n--;
            $letter = chr(65 + $n % 26).$letter;
            $n = intdiv($n, 26);
        }

        return $letter;
    }

    /** @param list<string> $columns */
    private function outputFormat(int $count, array $columns, bool $bilingual): string
    {
        $rows = $bilingual ? $count * 2 : $count;

        return implode("\n", [
            '=== OUTPUT FORMAT - follow exactly ===',
            '',
            'Reply with a tab-separated table and NOTHING else. No introduction, no '
                .'summary, no markdown, no code fences, no row numbers.',
            '',
            'The first line must be exactly this header row, with a TAB character '
                .'between each name:',
            '',
            implode("\t", $columns),
            '',
            'Then one line per row, values separated by TAB characters in the same order.',
            '',
            '- Use a real TAB between columns. Never a comma, never multiple spaces.',
            '- Never put a TAB or a line break inside a value: one row is one line.',
            '- Leave a value empty if it does not apply, but keep its TAB in place.',
            $bilingual
                ? "- Every question needs TWO rows, one per language, so {$count} questions = {$rows} rows."
                : "- Write exactly {$rows} rows after the header.",
        ]);
    }

    /**
     * What goes in each column. Values that are the same on every row are given
     * literally, so the model copies rather than invents - "MATHS", not "the
     * subject code".
     *
     * @param  list<string>  $columns
     * @param  list<string>  $mediums
     */
    private function columnGuide(
        QuestionType $type,
        array $columns,
        Subject $subject,
        ?Grade $grade,
        string $difficulty,
        ?ExamCategory $examCategory,
        ?int $year,
        ?string $source,
        array $mediums,
        ?QuestionGroup $questionGroup = null,
        ?Level $level = null,
    ): string {
        $bilingual = count($mediums) > 1;

        $guide = [
            'medium' => $bilingual
                ? 'ml for a Malayalam question, en for an English one. One language per row.'
                : "always {$mediums[0]}.",
            'class' => $grade === null
                ? 'leave empty - these questions suit any class.'
                : "always {$grade->number}.",
            'subject' => "always {$subject->code}.",
            'type' => "always {$type->value}.",
            'difficulty' => "always {$difficulty}.",
            'question' => 'the question text itself, in the language of that row.',
            'explanation' => 'one short sentence saying why the answer is right, in the same language. Students see it after answering.',
            /*
             * True/false is exactly one of two, so it gets the simpler rule and
             * no mention of multiples - offering the option there would only
             * invite "1,2", which is not a thing.
             *
             * For the rest, multiple correct answers are permitted but not
             * encouraged: a student has to tick every right option and no wrong
             * one to score, so a question with three answers is much harder than
             * it looks on paper. Saying "nearly always one" is what keeps a model
             * from producing a whole batch of them because it can.
             */
            'correct' => $type === QuestionType::TrueFalse
                ? 'write 1 if the statement is true, 2 if it is false. Just the number.'
                : 'the number of the correct option - 1 to '.self::MCQ_OPTIONS.'. Just the number, no letters, no brackets. '
                    .'If more than one option is right, list them separated by commas with no spaces, e.g. 1,3 - but keep '
                    .'this rare: a student must tick every correct option and no others to score, so nearly all of these '
                    .'should have a single answer.',
            'blanks' => 'every answer that should be marked correct, separated by commas - include common spellings and the other language\'s spelling. Write the blank in the question as ______ (six underscores).',
            'group' => 'a short code shared by the two language rows of the SAME question, e.g. Q1, Q2, Q3. It ties them together so a child is never shown the same question twice in two languages. Never reuse a code across different questions.',
            'question_group' => $questionGroup === null
                ? null
                : "always exactly: {$questionGroup->name}. Copy it character for character - it is matched by name against a set that already exists.",
            'general' => $questionGroup === null
                ? null
                : 'always no. These questions depend on the material, so they must never be served on their own in the ordinary practice feed.',
            'level' => $level === null
                ? null
                : "always {$level->level_number}. Just the number.",
            'exam' => "always {$examCategory?->code}.",
            'year' => "always {$year}.",
            'source' => "always {$source}.",
        ];

        for ($i = 1; $i <= self::MCQ_OPTIONS; $i++) {
            $guide["option_{$i}"] = $i === 1
                ? 'the answer choices, one per column. Do not letter or number them - just the text. Vary which one is correct across the questions.'
                : null;
        }

        if ($type === QuestionType::TrueFalse) {
            $guide['option_1'] = 'always True (or its Malayalam equivalent on an ml row).';
            $guide['option_2'] = 'always False (or its Malayalam equivalent on an ml row).';
        }

        for ($i = 1; $i <= self::MATCH_PAIRS; $i++) {
            $guide["pair_{$i}"] = $i === 1
                ? 'one pair per column, written as: left side | right side - with a vertical bar between them.'
                : null;
        }

        $lines = ['=== WHAT GOES IN EACH COLUMN ==='];

        foreach ($columns as $column) {
            if (($text = $guide[$column] ?? null) === null) {
                // Covered by the range label on the first of its family - see
                // familyLabel(). Skipping silently is what would leave a column
                // in the header with nothing said about it.
                continue;
            }

            $lines[] = $this->familyLabel($column, $columns, $guide).": {$text}";
        }

        if ($bilingual) {
            $lines[] = '';
            $lines[] = 'The two rows of a pair must be the SAME question properly translated - '
                .'not two different questions - and their options must be in the same order, '
                .'so `correct` is identical on both rows.';
        }

        return implode("\n", $lines);
    }

    /**
     * How a column is named in the guide - "option_1 … option_4" rather than
     * "option_1", when one line covers the whole numbered family.
     *
     * The alternative was repeating "same as option_1" three times, which reads
     * as padding and gives a model three more chances to treat the columns as
     * different. This way every header column is visibly accounted for and the
     * instruction is still written once.
     *
     * @param  list<string>  $columns
     * @param  array<string, string|null>  $guide
     */
    private function familyLabel(string $column, array $columns, array $guide): string
    {
        if (! preg_match('/^([a-z_]+_)1$/', $column, $matches)) {
            return $column;
        }

        $prefix = $matches[1];

        // Only collapse where the rest of the family has nothing of its own to
        // say - true/false documents option_1 and option_2 separately, and must
        // keep both lines.
        $siblings = array_values(array_filter(
            $columns,
            static fn (string $c): bool => str_starts_with($c, $prefix) && $c !== $column,
        ));

        if ($siblings === [] || ($guide[$siblings[0]] ?? null) !== null) {
            return $column;
        }

        return $column.' … '.end($siblings);
    }

    /**
     * A worked row, because one example is worth a page of instructions - and it
     * shows the tabs rather than describing them.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $mediums
     */
    private function example(
        QuestionType $type,
        array $columns,
        Subject $subject,
        ?Grade $grade,
        string $difficulty,
        ?ExamCategory $examCategory,
        ?int $year,
        ?string $source,
        bool $bilingual,
        array $mediums,
        ?QuestionGroup $questionGroup = null,
        ?Level $level = null,
        string $output = self::OUTPUT_FILE,
    ): string {
        $rows = [];

        foreach ($bilingual ? ['ml', 'en'] : $mediums as $medium) {
            $sample = $this->sample($type, $medium);

            $values = [
                'medium' => $medium,
                'class' => $grade?->number,
                'subject' => $subject->code,
                'type' => $type->value,
                'difficulty' => $difficulty,
                'question' => $sample['question'],
                'explanation' => $sample['explanation'],
                'correct' => $sample['correct'] ?? null,
                'blanks' => $sample['blanks'] ?? null,
                'group' => 'Q1',
                'question_group' => $questionGroup?->name,
                'general' => $questionGroup === null ? null : 'no',
                'level' => $level?->level_number,
                'exam' => $examCategory?->code,
                'year' => $year,
                'source' => $source,
            ];

            foreach ($sample['options'] ?? [] as $i => $option) {
                $values['option_'.($i + 1)] = $option;
            }

            foreach ($sample['pairs'] ?? [] as $i => $pair) {
                $values['pair_'.($i + 1)] = $pair;
            }

            $rows[] = collect($columns)
                ->map(fn (string $column): string => (string) ($values[$column] ?? ''))
                ->implode("\t");
        }

        $file = $output === self::OUTPUT_FILE;

        return implode("\n", [
            '=== EXAMPLE '.($bilingual ? '(one question, both languages)' : '(one row)').' ===',
            '',
            // The same lines serve both formats: in a file, each TAB is the
            // next cell, which is exactly how a pasted table lands too.
            ...($file ? ['What the top of the sheet looks like - each TAB below is the next cell:', ''] : []),
            implode("\t", $columns),
            ...$rows,
            '',
            $file
                ? 'Now build the real file with the real questions. Leave the example out of it.'
                : 'Now write the real rows. Output the header line once, then the rows, and nothing else.',
        ]);
    }

    /**
     * Sample content per type and language. Deliberately trivial general
     * knowledge: an example that needed subject expertise to read would teach
     * the model the wrong thing about difficulty.
     *
     * @return array<string, mixed>
     */
    private function sample(QuestionType $type, string $medium): array
    {
        $ml = $medium === Medium::Malayalam->value;

        return match (true) {
            $type === QuestionType::FillBlank => [
                'question' => $ml
                    ? 'കേരളത്തിന്റെ തലസ്ഥാനം ______ ആണ്.'
                    : 'The capital of Kerala is ______.',
                'explanation' => $ml
                    ? 'തിരുവനന്തപുരമാണ് കേരളത്തിന്റെ തലസ്ഥാനം.'
                    : 'Thiruvananthapuram is the capital of Kerala.',
                'blanks' => $ml
                    ? 'തിരുവനന്തപുരം, Thiruvananthapuram'
                    : 'Thiruvananthapuram, തിരുവനന്തപുരം, Trivandrum',
            ],

            $type === QuestionType::Match => [
                'question' => $ml ? 'ചേരുംപടി ചേർക്കുക' : 'Match the following',
                'explanation' => $ml
                    ? 'ഓരോ സംസ്ഥാനത്തിന്റെയും തലസ്ഥാനമാണ് ചേർക്കേണ്ടത്.'
                    : 'Each state is matched with its capital.',
                'pairs' => $ml
                    ? ['കേരളം | തിരുവനന്തപുരം', 'തമിഴ്‌നാട് | ചെന്നൈ', 'കർണാടക | ബെംഗളൂരു']
                    : ['Kerala | Thiruvananthapuram', 'Tamil Nadu | Chennai', 'Karnataka | Bengaluru'],
            ],

            $type === QuestionType::TrueFalse => [
                'question' => $ml
                    ? 'സൂര്യൻ കിഴക്കുദിക്കുന്നു.'
                    : 'The Sun rises in the east.',
                'explanation' => $ml
                    ? 'ഭൂമി കിഴക്കോട്ട് കറങ്ങുന്നതിനാൽ സൂര്യൻ കിഴക്കുദിക്കുന്നു.'
                    : 'The Earth spins eastward, so the Sun rises in the east.',
                'options' => $ml ? ['ശരി', 'തെറ്റ്'] : ['True', 'False'],
                'correct' => 1,
            ],

            default => [
                'question' => $ml
                    ? 'കേരളത്തിന്റെ തലസ്ഥാനം ഏത്?'
                    : 'What is the capital of Kerala?',
                'explanation' => $ml
                    ? 'തിരുവനന്തപുരമാണ് കേരളത്തിന്റെ തലസ്ഥാനം.'
                    : 'Thiruvananthapuram is the capital of Kerala.',
                'options' => $ml
                    ? ['കൊച്ചി', 'തിരുവനന്തപുരം', 'കോഴിക്കോട്', 'തൃശൂർ']
                    : ['Kochi', 'Thiruvananthapuram', 'Kozhikode', 'Thrissur'],
                'correct' => 2,
            ],
        };
    }
}
