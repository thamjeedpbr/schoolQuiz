<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\RecordAnswer;
use App\Actions\GrantSubscription;
use App\Actions\ServeQuestions;
use App\Actions\StartTrial;
use App\Enums\BillingPeriod;
use App\Enums\SubscriptionStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Exceptions\NoQuestionsAvailableException;
use App\Models\District;
use App\Models\PlanPrice;
use App\Models\Question;
use App\Models\School;
use App\Models\Student;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Artisan;

/**
 * A working dataset for somebody meeting the app for the first time.
 *
 * Deliberately NOT part of DatabaseSeeder: this invents children, schools and two
 * weeks of answers, and none of that belongs in a real installation. Run it on
 * purpose:
 *
 *     php artisan migrate:fresh --seed
 *     php artisan db:seed --class=DemoSeeder
 *
 * Answers are recorded through RecordAnswer, the same path the API uses, rather
 * than inserted directly - so the streaks, badges, levels, difficulty bands and
 * rollups in the demo are the ones the real code produces, not a fixture that
 * happens to look plausible.
 */
final class DemoSeeder extends Seeder
{
    private const PASSWORD = 'demo1234';

    /** How many days of history to invent. */
    private const DAYS = 10;

    public function run(ServeQuestions $serve, RecordAnswer $record): void
    {
        if (app()->isProduction()) {
            $this->command->error('DemoSeeder refuses to run in production.');

            return;
        }

        // Notifications are deliberately NOT faked: the two an answer can raise
        // are database-only, so letting them run gives the demo a populated inbox
        // without touching a mailbox or a device.
        $this->command->info('Building the demo dataset...');

        $schools = $this->schools();
        $this->fillQuestionBank();

        $students = $this->families($schools);

        $this->command->info("Answering questions for {$students->count()} students...");
        $this->simulate($students, $serve, $record);

        $this->varySubscriptions();

        $this->command->info('Rebuilding leaderboards...');
        Artisan::call('quiz:rebuild-leaderboards', ['--subjects' => true, '--categories' => true]);

        $this->report($students);
    }

    /**
     * Three schools in two districts - enough that school, sub-district and
     * district boards each have something to rank, and a student with no school
     * is visibly absent from the school board rather than ranked in a phantom one.
     *
     * @return array<string, School>
     */
    private function schools(): array
    {
        $ekm = District::query()->where('code', 'EKM')->firstOrFail();
        $tvm = District::query()->where('code', 'TVM')->firstOrFail();

        $ekmSub = SubDistrict::query()->where('district_id', $ekm->id)->firstOrFail();
        $tvmSub = SubDistrict::query()->where('district_id', $tvm->id)->firstOrFail();

        return [
            'aluva' => $this->school('25001', 'Government HSS Aluva', 'ഗവൺമെന്റ് എച്ച്എസ്എസ് ആലുവ', $ekmSub),
            'perumbavoor' => $this->school('25014', 'St Marys UP School Perumbavoor', 'സെന്റ് മേരീസ് യുപി സ്കൂൾ', $ekmSub),
            'kazhakkoottam' => $this->school('43012', 'Government LP School Kazhakkoottam', 'ഗവ. എൽപി സ്കൂൾ കഴക്കൂട്ടം', $tvmSub),
        ];
    }

    private function school(string $code, string $en, string $ml, SubDistrict $sub): School
    {
        return School::query()->updateOrCreate(['code' => $code], [
            'name_en' => $en,
            'name_ml' => $ml,
            'sub_district_id' => $sub->id,
            'district_id' => $sub->district_id,
            'state_id' => $sub->district->state_id,
            'category' => 'HSS',
            'management' => 'govt',
            'is_active' => true,
        ]);
    }

    /**
     * The seeded bank is a handful of hand-written questions - enough to show the
     * shape, nowhere near enough for ten days of answering. Top it up so the feed
     * does not run dry halfway through the simulation and leave half the demo
     * students with no history.
     */
    private function fillQuestionBank(): void
    {
        $subjects = Subject::query()->active()->pluck('id')->all();

        foreach (range(1, 7) as $classNumber) {
            foreach ([Medium::Malayalam, Medium::English] as $medium) {
                foreach (Difficulty::cases() as $difficulty) {
                    $existing = Question::query()
                        ->where('medium', $medium)
                        ->where('difficulty', $difficulty)
                        ->whereRelation('grade', 'number', $classNumber)
                        ->count();

                    if ($existing >= 12) {
                        continue;
                    }

                    Question::factory()
                        ->count(12 - $existing)
                        ->inGrade($classNumber)
                        ->medium($medium)
                        ->difficulty($difficulty)
                        ->withOptions()
                        ->create(['subject_id' => fake()->randomElement($subjects)]);
                }
            }
        }
    }

    /**
     * Five accounts, six children. One account holds two siblings, because the
     * "one login, many students" case is the one most likely to be got wrong
     * downstream and the demo should make it visible immediately.
     *
     * @param  array<string, School>  $schools
     * @return \Illuminate\Support\Collection<int, Student>
     */
    private function families(array $schools): \Illuminate\Support\Collection
    {
        $students = collect();

        // A parent with two children in different classes and different mediums.
        $parent = $this->account('Reshma Nair', 'parent@demo.test', '9847000001');
        $students->push($this->student($parent, 'Adithya', 6, $schools['aluva'], Medium::Malayalam, isDefault: true));
        $students->push($this->student($parent, 'Ananya', 4, $schools['aluva'], Medium::English, isDefault: false));

        // Classic LSS candidate: class 4.
        $students->push($this->student(
            $this->account('Fathima Beevi', 'lss@demo.test', '9847000002'),
            'Fathima', 4, $schools['kazhakkoottam'], Medium::Malayalam, isDefault: true,
        ));

        // Classic USS candidate: class 7.
        $students->push($this->student(
            $this->account('Arjun Menon', 'uss@demo.test', '9847000003'),
            'Arjun', 7, $schools['perumbavoor'], Medium::English, isDefault: true,
        ));

        // Same school as Arjun, so the school board has a contest in it.
        $students->push($this->student(
            $this->account('Devika Raj', 'uss2@demo.test', '9847000004'),
            'Devika', 7, $schools['perumbavoor'], Medium::Malayalam, isDefault: true,
        ));

        // No school at all. This one appears on the overall and class boards and
        // on none of the geographic ones - state and district are derived from the
        // school, and a student with no school is not "rank 1 of school 0".
        $noSchool = $this->account('Hari Kumar', 'noschool@demo.test', '9847000005');
        $students->push($this->student($noSchool, 'Hari', 5, null, Medium::Malayalam, isDefault: true));

        return $students;
    }

    private function account(string $name, string $email, string $phone): User
    {
        $user = User::query()->updateOrCreate(['email' => $email], [
            'name' => $name,
            'phone' => $phone,
            'password' => self::PASSWORD,
            'status' => 'active',
        ]);

        $user->syncRoles(['student']);

        // Every real account has one, so a demo account without one would read
        // as lapsed and be capped at five answers a day.
        app(StartTrial::class)($user);

        return $user;
    }

    private function student(
        User $account,
        string $name,
        int $classNumber,
        ?School $school,
        Medium $medium,
        bool $isDefault,
    ): Student {
        return Student::factory()
            ->forAccount($account)
            ->inGrade($classNumber)
            ->create([
                'name' => $name,
                'school_id' => $school?->id,
                'medium_preference' => $medium,
                'is_default' => $isDefault,
            ]);
    }

    /**
     * Ten days of answering, through the real feed and the real answer path.
     *
     * Time is moved rather than dates being written: RecordAnswer stamps
     * `answered_at` and the daily rollup from `now()`, so travelling is the only
     * way to produce history the ranking code will agree with.
     *
     * @param  \Illuminate\Support\Collection<int, Student>  $students
     */
    private function simulate(\Illuminate\Support\Collection $students, ServeQuestions $serve, RecordAnswer $record): void
    {
        $start = CarbonImmutable::now()->subDays(self::DAYS - 1)->setTime(16, 0);

        for ($day = 0; $day < self::DAYS; $day++) {
            $date = $start->addDays($day);

            foreach ($students as $index => $student) {
                // Not everybody practises every day - a streak nobody ever breaks
                // is not a streak worth showing.
                if ($day > 0 && ($day + $index) % 5 === 0) {
                    continue;
                }

                $this->answerSome($student, $date, $serve, $record, fake()->numberBetween(3, 8));
            }
        }

        CarbonImmutable::setTestNow();
        \Illuminate\Support\Carbon::setTestNow();
    }

    private function answerSome(
        Student $student,
        CarbonImmutable $date,
        ServeQuestions $serve,
        RecordAnswer $record,
        int $count,
    ): void {
        for ($i = 0; $i < $count; $i++) {
            CarbonImmutable::setTestNow($date->addMinutes($i * 3));
            \Illuminate\Support\Carbon::setTestNow($date->addMinutes($i * 3));

            try {
                $questions = $serve($student->fresh());
            } catch (NoQuestionsAvailableException) {
                return;     // this student has cleared the bank
            }

            foreach ($questions as $question) {
                $this->answer($student->fresh(), $question, $record);
            }
        }
    }

    /**
     * Answers correctly about three times in four, so the demo has wrong answers
     * coming back on the review ladder and accuracy figures that are not all 100%.
     */
    private function answer(Student $student, Question $question, RecordAnswer $record): void
    {
        $question->loadMissing('options');

        $correct = $question->options->firstWhere('is_correct', true);
        $wrong = $question->options->firstWhere('is_correct', false);

        $chosen = (fake()->numberBetween(1, 100) <= 75 ? $correct : $wrong) ?? $correct;

        if ($chosen === null) {
            return;
        }

        $record(
            $student,
            $question,
            ['option_ids' => [$chosen->id]],
            fake()->numberBetween(4_000, 25_000),
        );
    }

    /**
     * Not every demo family is mid-trial.
     *
     * One account is put on a paid yearly plan and one is expired, because the
     * states worth looking at in a demo are the ones the app has to handle
     * differently - a subscriber, and somebody who has run out.
     */
    private function varySubscriptions(): void
    {
        $paidPrice = PlanPrice::query()
            ->whereRelation('plan', 'code', 'FAMILY')
            ->where('period', BillingPeriod::Yearly)
            ->first();

        // Through GrantSubscription, not by writing the row - so the demo shows
        // the history an administrator would actually leave behind, rather than
        // a paid account whose story starts and ends at "trial started".
        $grant = app(GrantSubscription::class);
        $admin = User::query()->where('email', config('quiz.admin.email'))->first();

        $subscriber = User::query()->where('email', 'uss@demo.test')->first();

        if ($subscriber !== null && $paidPrice !== null) {
            $grant($subscriber, [
                'plan_id' => $paidPrice->plan_id,
                'plan_price_id' => $paidPrice->id,
                'status' => SubscriptionStatus::Active->value,
                'extra_students' => 1,
                'ends_at' => CarbonImmutable::now()->addMonths(11)->toDateString(),
                'reason' => 'Paid by UPI, ref DEMO-4471. Third child added.',
            ], $admin);
        }

        $lapsed = User::query()->where('email', 'noschool@demo.test')->first();

        if ($lapsed !== null) {
            $grant($lapsed, [
                'status' => SubscriptionStatus::Expired->value,
                'ends_at' => CarbonImmutable::now()->subDays(3)->toDateString(),
                'reason' => 'Trial ended and was not renewed.',
            ], $admin);
        }
    }

    /** @param \Illuminate\Support\Collection<int, Student> $students */
    private function report(\Illuminate\Support\Collection $students): void
    {
        $this->command->newLine();
        $this->command->info('Demo accounts - password: '.self::PASSWORD);

        $this->command->table(
            ['Account', 'Student', 'Class', 'School', 'Medium', 'Answered', 'Points'],
            $students->map(fn (Student $s): array => [
                $s->account->email,
                $s->name,
                $s->grade?->number,
                $s->school_id === null ? '-' : $s->school->name_en,
                $s->medium_preference->value,
                $s->fresh()->total_answered,
                $s->fresh()->points_total,
            ])->all(),
        );

        $this->command->info('Admin panel: /admin - '.config('quiz.admin.email'));
    }
}
