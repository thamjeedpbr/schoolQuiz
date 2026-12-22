<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\SaveQuestion;
use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Subject;
use Illuminate\Database\Seeder;

/**
 * Sample LSS/USS-style questions covering all five types and both mediums.
 *
 * Each entry lists a Malayalam version and an English version; the seeder creates
 * them as separate questions and links them, which is exactly how the admin API
 * works. That link is what stops a student who switches medium from being served
 * the same question twice.
 */
final class QuestionSeeder extends Seeder
{
    public function run(SaveQuestion $save): void
    {
        foreach ($this->questions() as $pair) {
            $shared = $pair['shared'];

            $malayalam = $save->create([...$shared, ...$pair['ml'], 'medium' => Medium::Malayalam->value]);
            $english = $save->create([...$shared, ...$pair['en'], 'medium' => Medium::English->value]);

            // Both halves of a pair get their own copy: the collection is
            // single-file per question, and a student is only ever served one
            // medium, so sharing a file between them would buy nothing.
            if (isset($pair['image'])) {
                $this->attachImage($malayalam, $pair['image']);
                $this->attachImage($english, $pair['image']);
            }

            $malayalam->linkTranslation($english);

            // Hand-written and checked with the code, so verified on arrival -
            // otherwise a fresh seed would serve nothing at all.
            foreach ([$malayalam, $english] as $question) {
                $question->forceFill(['verified_at' => now()])->save();
            }
        }
    }

    /**
     * An image_identify question without a picture cannot be answered, so this
     * fails loudly rather than seeding a broken question.
     */
    private function attachImage(Question $question, string $file): void
    {
        $path = database_path("seeders/assets/{$file}");

        if (! is_file($path)) {
            throw new \RuntimeException("Seed image missing: {$path}");
        }

        $question->addMedia($path)->preservingOriginal()->toMediaCollection(Question::IMAGE);
    }

    /** @return list<array{shared: array<string, mixed>, ml: array<string, mixed>, en: array<string, mixed>, image?: string}> */
    private function questions(): array
    {
        $grade = fn (int $n): int => Grade::query()->where('number', $n)->value('id');
        $subject = fn (string $code): int => Subject::query()->where('code', $code)->value('id');
        $exam = fn (string $code): ?int => ExamCategory::query()->where('code', $code)->value('id');

        return [
            // MCQ - the bulk of the bank.
            [
                'shared' => [
                    'grade_id' => $grade(4),
                    'subject_id' => $subject('SOCIAL_SCIENCE'),
                    'exam_category_id' => $exam('LSS'),
                    'type' => QuestionType::Mcq->value,
                    'difficulty' => Difficulty::Easy->value,
                    'status' => ContentStatus::Active->value,
                ],
                'ml' => [
                    'body' => 'കേരളത്തിന്റെ തലസ്ഥാനം ഏതാണ്?',
                    'explanation' => 'തിരുവനന്തപുരമാണ് കേരളത്തിന്റെ തലസ്ഥാനം.',
                    'options' => [
                        ['body' => 'തിരുവനന്തപുരം', 'is_correct' => true],
                        ['body' => 'കൊച്ചി', 'is_correct' => false],
                        ['body' => 'കോഴിക്കോട്', 'is_correct' => false],
                        ['body' => 'തൃശൂർ', 'is_correct' => false],
                    ],
                ],
                'en' => [
                    'body' => 'What is the capital of Kerala?',
                    'explanation' => 'Thiruvananthapuram is the capital of Kerala.',
                    'options' => [
                        ['body' => 'Thiruvananthapuram', 'is_correct' => true],
                        ['body' => 'Kochi', 'is_correct' => false],
                        ['body' => 'Kozhikode', 'is_correct' => false],
                        ['body' => 'Thrissur', 'is_correct' => false],
                    ],
                ],
            ],

            // True / false.
            [
                'shared' => [
                    'grade_id' => $grade(3),
                    'subject_id' => $subject('EVS'),
                    'type' => QuestionType::TrueFalse->value,
                    'difficulty' => Difficulty::Easy->value,
                    'status' => ContentStatus::Active->value,
                ],
                'ml' => [
                    'body' => 'സൂര്യൻ കിഴക്ക് ഉദിക്കുന്നു.',
                    'explanation' => 'ശരി - സൂര്യൻ എപ്പോഴും കിഴക്കാണ് ഉദിക്കുന്നത്.',
                    'options' => [
                        ['body' => 'ശരി', 'is_correct' => true],
                        ['body' => 'തെറ്റ്', 'is_correct' => false],
                    ],
                ],
                'en' => [
                    'body' => 'The sun rises in the east.',
                    'explanation' => 'True - the sun always rises in the east.',
                    'options' => [
                        ['body' => 'True', 'is_correct' => true],
                        ['body' => 'False', 'is_correct' => false],
                    ],
                ],
            ],

            // Match the following - answers live in payload, not options.
            [
                'shared' => [
                    'grade_id' => $grade(6),
                    'subject_id' => $subject('BASIC_SCIENCE'),
                    'exam_category_id' => $exam('LSS'),
                    'type' => QuestionType::Match->value,
                    'difficulty' => Difficulty::Medium->value,
                    'status' => ContentStatus::Active->value,
                ],
                'ml' => [
                    'body' => 'ചേരുംപടി ചേർക്കുക.',
                    'payload' => ['pairs' => [
                        ['left' => 'ഹൃദയം', 'right' => 'രക്തം പമ്പ് ചെയ്യുന്നു'],
                        ['left' => 'ശ്വാസകോശം', 'right' => 'ശ്വസനം'],
                        ['left' => 'വൃക്ക', 'right' => 'രക്തം ശുദ്ധീകരിക്കുന്നു'],
                    ]],
                ],
                'en' => [
                    'body' => 'Match the following.',
                    'payload' => ['pairs' => [
                        ['left' => 'Heart', 'right' => 'Pumps blood'],
                        ['left' => 'Lungs', 'right' => 'Breathing'],
                        ['left' => 'Kidney', 'right' => 'Filters blood'],
                    ]],
                ],
            ],

            // Fill in the blank - several accepted spellings per blank.
            [
                'shared' => [
                    'grade_id' => $grade(5),
                    'subject_id' => $subject('MATHS'),
                    'type' => QuestionType::FillBlank->value,
                    'difficulty' => Difficulty::Medium->value,
                    'status' => ContentStatus::Active->value,
                ],
                'ml' => [
                    'body' => 'ഒരു ത്രികോണത്തിന്റെ കോണുകളുടെ ആകെത്തുക ______ ഡിഗ്രിയാണ്.',
                    'payload' => ['blanks' => [
                        ['position' => 1, 'accepted' => ['180', '൧൮൦'], 'case_sensitive' => false],
                    ]],
                    'explanation' => 'ഏതു ത്രികോണത്തിന്റെയും കോണുകളുടെ തുക 180 ഡിഗ്രിയാണ്.',
                ],
                'en' => [
                    'body' => 'The angles of a triangle add up to ______ degrees.',
                    'payload' => ['blanks' => [
                        ['position' => 1, 'accepted' => ['180', 'one hundred eighty'], 'case_sensitive' => false],
                    ]],
                    'explanation' => 'The angles of any triangle always add up to 180 degrees.',
                ],
            ],

            /*
             * Image identification - same option shape as MCQ, but it is the only
             * type that is nonsense without a file attached, so this pair ships
             * with one (see run(): the image is added after create()).
             *
             * A shape rather than the national bird: the seeder can only attach
             * artwork it actually has, and a question asking which bird is in the
             * picture, with no picture, is unanswerable. Better a plain question
             * that works than a charming one that does not.
             */
            [
                'shared' => [
                    'grade_id' => $grade(2),
                    'subject_id' => $subject('MATHS'),
                    'type' => QuestionType::ImageIdentify->value,
                    'difficulty' => Difficulty::Easy->value,
                    'status' => ContentStatus::Active->value,
                ],
                'image' => 'shape-triangle.png',
                'ml' => [
                    'body' => 'ചിത്രത്തിലുള്ള ആകൃതി ഏതാണ്?',
                    'payload' => ['hint' => 'വശങ്ങൾ എണ്ണിനോക്കൂ'],
                    'options' => [
                        ['body' => 'ത്രികോണം', 'is_correct' => true],
                        ['body' => 'ചതുരം', 'is_correct' => false],
                        ['body' => 'വൃത്തം', 'is_correct' => false],
                        ['body' => 'ദീർഘചതുരം', 'is_correct' => false],
                    ],
                ],
                'en' => [
                    'body' => 'Which shape is shown in the picture?',
                    'payload' => ['hint' => 'Count the sides'],
                    'options' => [
                        ['body' => 'Triangle', 'is_correct' => true],
                        ['body' => 'Square', 'is_correct' => false],
                        ['body' => 'Circle', 'is_correct' => false],
                        ['body' => 'Rectangle', 'is_correct' => false],
                    ],
                ],
            ],

            // A harder one, to give the difficulty ladder somewhere to climb.
            [
                'shared' => [
                    'grade_id' => $grade(7),
                    'subject_id' => $subject('MATHS'),
                    'exam_category_id' => $exam('LSS'),
                    'type' => QuestionType::Mcq->value,
                    'difficulty' => Difficulty::Hard->value,
                    'status' => ContentStatus::Active->value,
                    'year' => 2024,
                    'source' => 'USS previous paper',
                ],
                'ml' => [
                    'body' => '15% ഇളവിനു ശേഷം ഒരു പുസ്തകത്തിന്റെ വില 340 രൂപയാണ്. യഥാർത്ഥ വില എത്ര?',
                    'explanation' => '340 / 0.85 = 400 രൂപ.',
                    'options' => [
                        ['body' => '400 രൂപ', 'is_correct' => true],
                        ['body' => '391 രൂപ', 'is_correct' => false],
                        ['body' => '380 രൂപ', 'is_correct' => false],
                        ['body' => '425 രൂപ', 'is_correct' => false],
                    ],
                ],
                'en' => [
                    'body' => 'After a 15% discount a book costs Rs 340. What was the original price?',
                    'explanation' => '340 / 0.85 = Rs 400.',
                    'options' => [
                        ['body' => 'Rs 400', 'is_correct' => true],
                        ['body' => 'Rs 391', 'is_correct' => false],
                        ['body' => 'Rs 380', 'is_correct' => false],
                        ['body' => 'Rs 425', 'is_correct' => false],
                    ],
                ],
            ],
        ];
    }
}
