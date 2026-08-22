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
            'group',
            'question_group', 'general', 'level',
            'exam', 'year', 'source',
        ];
    }

    /** @return list<list<string|int|null>> */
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
                null,
                null, null,
                null,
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
                null,
                null, null,
                null,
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
                null,
                null, null,
                null,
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
                null,
                null, null,
                null,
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
                null,
                null, null,
                null,
                'USS', null, null,
            ],

            /*
             * The same question in both languages, tied together by `group`.
             *
             * Any word will do - it is thrown away after the import and exists
             * only to say "these two rows are one question". A child is served
             * whichever row matches their medium, and answering it retires the
             * twin, so switching medium never hands them the same question twice.
             */
            [
                'ml', 4, 'GK', 'mcq', 'easy',
                'കേരളത്തിന്റെ തലസ്ഥാനം ഏത്?', 'തിരുവനന്തപുരം ആണ് തലസ്ഥാനം.',
                'തിരുവനന്തപുരം', 'കൊച്ചി', 'കോഴിക്കോട്', 'തൃശൂർ', null, null,
                '1',
                null,
                null, null, null, null, null,
                'KERALA-CAPITAL',
                null, null,
                null,
                'LSS', null, null,
            ],
            [
                'en', 4, 'GK', 'mcq', 'easy',
                'What is the capital of Kerala?', 'Thiruvananthapuram is the capital.',
                'Thiruvananthapuram', 'Kochi', 'Kozhikode', 'Thrissur', null, null,
                '1',
                null,
                null, null, null, null, null,
                'KERALA-CAPITAL',
                null, null,
                null,
                'LSS', null, null,
            ],

            /*
             * A question with no language in it at all.
             *
             * `any` in the medium column serves this one row to BOTH Malayalam
             * and English students. Only use it when nothing in the question or
             * its options needs reading - numbers, symbols, a picture. Anything
             * with words in it needs two rows and a `group` code instead.
             */
            [
                'any', 4, 'MATHS', 'mcq', 'easy',
                '7 × 8 = ?', '7 × 8 = 56.',
                '56', '54', '63', '48', null, null,
                '1',
                null,
                null, null, null, null, null,
                null,
                null, null,
                null,
                null, null, null,
            ],

            /*
             * A question about a passage, filed under a set.
             *
             * `question_group` is NOT `group`. `group` above pairs two languages
             * of one question; this names a set that already exists on the
             * Question groups screen, and it must be spelled the same and be in
             * the same medium or the row is rejected.
             *
             * `general` is "no" because the question cannot be answered without
             * the passage - so it is kept out of the ordinary feed, where it
             * would appear between two unrelated maths questions.
             */
            [
                'en', null, 'GK', 'mcq', 'easy',
                'What was the kingfisher holding when it came back up?',
                'It caught a small fish, held crossways in its beak.',
                'A small fish', 'A twig', 'Nothing at all', 'A leaf', null, null,
                '1',
                null,
                null, null, null, null, null,
                null,
                'The Kingfisher', 'no',
                null,
                null, null, null,
            ],
        ];
    }
}
