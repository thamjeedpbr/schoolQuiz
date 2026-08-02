<?php

declare(strict_types=1);

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

/**
 * The spreadsheet an editor downloads, fills and uploads.
 *
 * The example rows are the instructions: one row per question type, showing
 * exactly how options, the answer key, blanks and match pairs are written. An
 * editor deletes the examples and keeps the headers.
 *
 * The headers here MUST stay in step with what QuestionImporter reads - a
 * template that names a column the importer ignores is worse than none.
 */
final class QuestionTemplateExport implements FromArray, WithHeadings
{
    /** @return list<string> */
    public function headings(): array
    {
        return [
            'medium', 'class', 'subject', 'type', 'difficulty',
            'question', 'explanation',
            'option_1', 'option_2', 'option_3', 'option_4', 'option_5', 'option_6',
            'correct',
            'blanks',
            'pair_1', 'pair_2', 'pair_3', 'pair_4', 'pair_5',
            'exam', 'year', 'source',
        ];
    }

    /** @return list<list<string|int|null>> */
    public function array(): array
    {
        return [
            // MCQ, Malayalam: four options, the first is right.
            [
                'ml', 4, 'MATHS', 'mcq', 'easy',
                '12 + 8 = ?', 'പന്ത്രണ്ടും എട്ടും കൂട്ടിയാൽ ഇരുപത്.',
                '20', '18', '22', '16', null, null,
                '1',
                null,
                null, null, null, null, null,
                'LSS', 2023, 'LSS 2023 paper',
            ],
            // True/false, English: two options, the answer key still points at one.
            [
                'en', 5, 'EVS', 'true_false', 'easy',
                'The Sun rises in the east.', 'It does - the Earth spins eastward.',
                'True', 'False', null, null, null, null,
                '1',
                null,
                null, null, null, null, null,
                'USS', null, null,
            ],
            // Fill in the blank: every accepted answer, comma separated.
            [
                'en', 4, 'GK', 'fill_blank', 'medium',
                'The capital of Kerala is ______.', null,
                null, null, null, null, null, null,
                null,
                'Thiruvananthapuram, തിരുവനന്തപുരം, Trivandrum',
                null, null, null, null, null,
                'LSS', null, null,
            ],
            // No class: general knowledge that suits any child. A blank class
            // column is a deliberate answer, and the row every importer will
            // copy when they mean "show this to everybody".
            [
                'en', null, 'GK', 'mcq', 'easy',
                'How many days are there in a leap year?', 'Every fourth year gains a day.',
                '366', '365', '364', '367', null, null,
                '1',
                null,
                null, null, null, null, null,
                null, null, null,
            ],
            // Match the following: each pair is "left | right" in one cell.
            [
                'ml', 6, 'GK', 'match', 'medium',
                'ചേരുംപടി ചേർക്കുക', null,
                null, null, null, null, null, null,
                null,
                null,
                'കേരളം | തിരുവനന്തപുരം', 'തമിഴ്നാട് | ചെന്നൈ', 'കർണാടക | ബെംഗളൂരു', null, null,
                'USS', null, null,
            ],
        ];
    }
}
