<?php

declare(strict_types=1);

use App\Enums\Medium;
use App\Enums\PushDestination;
use App\Enums\PushRepeat;
use App\Enums\SubscriptionStatus;
use App\Models\Badge;
use App\Models\DailyQuiz;
use App\Models\DailyQuizAnswer;
use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Student;
use App\Models\User;
use App\Notifications\BadgeEarned;
use App\Support\AppSettings;
use App\Support\PushCredentials;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    config(['quiz.push.web_link' => 'https://hywill.in/app/notifications', 'quiz.daily_quiz.size' => 2]);
    $this->travelTo(CarbonImmutable::parse('2027-01-11 18:00'));   // a Monday

    PushCredentials::store(fakeServiceAccount(), null);
    fakeFcm();

    $this->admin = User::factory()->admin()->create();
    $this->student = makeStudent(4, ['name' => 'Anu']);
    $this->account = $this->student->account;
    phoneFor($this->account, 'anu-phone');
});

function phoneFor(User $account, string $token, string $locale = 'en'): void
{
    DeviceToken::query()->create(['user_id' => $account->id, 'token' => $token, 'platform' => 'android', 'locale' => $locale]);
}

function siblingOf(Student $student, int $class, array $attributes = []): Student
{
    return Student::factory()->forAccount($student->account)->inGrade($class)->create($attributes);
}

/** @param  array<string, mixed>  $with */
function announce(array $with = []): TestResponse
{
    return test()->actingAs(test()->admin)->post('/admin/push/broadcasts', [
        'title_en' => 'Hello',
        'body_en' => 'A message',
        'audience' => 'everyone',
        ...$with,
    ]);
}

function liveGroup(int $class = 4, Medium $medium = Medium::Malayalam): QuestionGroup
{
    $group = QuestionGroup::factory()->inGrade($class)->medium($medium)->create();
    $group->questions()->attach(Question::factory()->inGrade($class)->withOptions()->create());

    return $group;
}

/** @return list<string> */
function pushedTo(): array
{
    return collect(fcmMessages())->pluck('token')->sort()->values()->all();
}

describe('where a tap goes', function () {
    it('sends the destination as a key, in the push and in the inbox', function () {
        announce(['destination' => 'leaderboards'])->assertSessionHasNoErrors();

        $data = fcmMessages()[0]['data'];
        $inbox = $this->account->notifications()->sole();

        expect($data['destination'])->toBe('leaderboards')
            ->and($data['notification_id'])->toBe($inbox->id)
            // For any child: the app stays on whoever is answering.
            ->and($data)->not->toHaveKey('student_ids')
            // Older website versions read only this, and open the inbox.
            ->and(fcmMessages()[0]['webpush']['fcm_options']['link'])->toBe('https://hywill.in/app/notifications');

        actingAsStudent($this->student)->getJson('/api/v1/notifications')
            ->assertJsonPath('data.0.destination', 'leaderboards')
            ->assertJsonPath('data.0.destination_id', null)
            ->assertJsonPath('data.0.student_ids', []);
    });

    it('opens the notifications page when nothing was chosen', function () {
        announce()->assertSessionHasNoErrors();

        expect(fcmMessages()[0]['data']['destination'])->toBe('notifications');
    });

    it('refuses anything that is not on the list', function (string $destination) {
        announce(['destination' => $destination])->assertSessionHasErrors('destination');

        expect(PushBroadcast::query()->count())->toBe(0);
    })->with(['https://example.com', '/app/play', 'nonsense']);

    it('gives the automatic notifications a destination too', function () {
        $badge = Badge::query()->create([
            'code' => 'b', 'name' => ['en' => 'B', 'ml' => 'B'], 'description' => ['en' => 'B', 'ml' => 'B'],
            'icon' => 'star', 'criteria' => ['type' => 'total_answered', 'value' => 1], 'order' => 1, 'is_active' => true,
        ]);
        $this->account->notify(new BadgeEarned($this->student, $badge));

        expect(fcmMessages()[0]['data']['destination'])->toBe('badges');
    });

    it('reads a destination into inbox rows from before there was one', function () {
        $old = fn (string $type, array $more = []): array => [
            'id' => fake()->uuid(), 'type' => 'x', 'notifiable_type' => $this->account->getMorphClass(),
            'notifiable_id' => $this->account->id, 'created_at' => now(), 'updated_at' => now(),
            'data' => json_encode(['type' => $type, 'student_id' => $this->student->id, 'title' => ['en' => 'T'], 'body' => ['en' => 'B'], ...$more]),
        ];
        DB::table('notifications')->insert([$old('level_up'), $old('support_replied', ['support_ticket_id' => 9]), $old('announcement')]);

        $rows = collect(actingAsStudent($this->student)->getJson('/api/v1/notifications')->json('data'))->keyBy('type');

        expect($rows['level_up']['destination'])->toBe('journey')
            ->and($rows['level_up']['student_ids'])->toBe([$this->student->id])
            ->and($rows['support_replied']['destination'])->toBe('help_desk')
            ->and($rows['support_replied']['destination_id'])->toBe(9)
            ->and($rows['announcement']['destination'])->toBe('notifications');
    });
});

describe('a question group', function () {
    it('goes only to families with a child who can open it, and names that child', function () {
        $group = liveGroup(4);
        $younger = siblingOf($this->student, 2);
        $wrongMedium = makeStudent(4, ['medium_preference' => 'en']);
        $tooYoung = makeStudent(3);
        $older = makeStudent(5);
        phoneFor($wrongMedium->account, 'english');
        phoneFor($tooYoung->account, 'class3');
        phoneFor($older->account, 'class5');

        announce(['destination' => 'question_group', 'question_group_id' => $group->id])->assertSessionHasNoErrors();

        // Older follows the bank's rule: their own class and every one below it.
        $expected = $older->exam_category_id === $this->student->exam_category_id ? ['anu-phone', 'class5'] : ['anu-phone'];
        $mine = collect(fcmMessages())->firstWhere('token', 'anu-phone')['data'];

        expect(pushedTo())->toBe($expected)
            ->and($mine['destination'])->toBe('question_group')
            ->and($mine['destination_id'])->toBe((string) $group->id)
            ->and($mine['student_ids'])->toBe((string) $this->student->id)
            ->and($mine['student_ids'])->not->toContain((string) $younger->id);
    });

    it('agrees with what the app would let each child open', function () {
        $group = liveGroup(4);
        $children = [makeStudent(3), makeStudent(4), makeStudent(5), makeStudent(4, ['medium_preference' => 'en'])];

        foreach ($children as $child) {
            $opens = actingAsStudent($child)->getJson("/api/v1/question-groups/{$group->id}")->status() !== 404;

            expect(Student::query()->whoMayOpen($group)->whereKey($child->id)->exists())->toBe($opens);
        }
    });

    it('refuses a set that is missing, empty, or not live when it goes out', function () {
        $empty = QuestionGroup::factory()->create();
        $ended = liveGroup();
        $ended->update(['ends_at' => now()->addDay()]);

        announce(['destination' => 'question_group'])->assertSessionHasErrors('question_group_id');
        announce(['destination' => 'question_group', 'question_group_id' => $empty->id])->assertSessionHasErrors('question_group_id');
        announce(['destination' => 'question_group', 'question_group_id' => $ended->id])->assertSessionHasNoErrors();
        announce([
            'destination' => 'question_group', 'question_group_id' => $ended->id,
            'when' => 'later', 'scheduled_at' => '2027-01-15T10:00',
        ])->assertSessionHasErrors('question_group_id');
    });

    it('says so when no child on the one account can open it', function () {
        announce([
            'destination' => 'question_group', 'question_group_id' => liveGroup(7)->id,
            'audience' => 'account', 'account' => $this->account->email,
        ])->assertSessionHasErrors('question_group_id');
    });
});

describe('paid and unpaid families', function () {
    it('sends to exactly the families it names', function (string $audience, array $expected) {
        $paid = makeStudent(4);
        subscriptionOf($paid)->update(['status' => SubscriptionStatus::Active, 'ends_at' => now()->addMonth()]);
        $cancelled = makeStudent(4);
        subscriptionOf($cancelled)->update(['status' => SubscriptionStatus::Cancelled, 'ends_at' => now()->addMonth()]);
        $lapsed = makeStudent(4);
        subscriptionOf($lapsed)->update(['status' => SubscriptionStatus::Active, 'ends_at' => now()->subDay()]);

        phoneFor($paid->account, 'paid');
        phoneFor($cancelled->account, 'cancelled');
        phoneFor($lapsed->account, 'lapsed');

        announce(['plan_audience' => $audience])->assertSessionHasNoErrors();

        // anu-phone is on the trial every new student gets.
        expect(pushedTo())->toBe($expected);
    })->with([
        ['paid', ['cancelled', 'paid']],
        ['not_paid', ['anu-phone', 'lapsed']],
        ['trial', ['anu-phone']],
        ['no_plan', ['lapsed']],
    ]);
});

describe('scheduling', function () {
    it('waits for its time, then goes out once', function () {
        announce(['when' => 'later', 'scheduled_at' => '2027-01-11T19:30', 'destination' => 'daily_quiz'])->assertSessionHasNoErrors();

        $this->artisan('push:send-due');
        expect(fcmMessages())->toBe([])
            ->and($this->account->notifications()->count())->toBe(0);

        $this->travelTo(CarbonImmutable::parse('2027-01-11 19:30:20'));
        $this->artisan('push:send-due');
        $this->artisan('push:send-due');

        expect(pushedTo())->toBe(['anu-phone'])
            ->and(PushBroadcast::query()->sole()->status)->toBe(PushBroadcast::SENT);
    });

    it('refuses a time that has passed', function () {
        announce(['when' => 'later', 'scheduled_at' => '2027-01-11T17:59'])->assertSessionHasErrors('scheduled_at');
        announce(['when' => 'later'])->assertSessionHasErrors('scheduled_at');
    });

    it('can be changed or cancelled until it goes out, and not after', function () {
        announce(['when' => 'later', 'scheduled_at' => '2027-01-11T19:30']);
        $broadcast = PushBroadcast::query()->sole();

        $this->actingAs($this->admin)->get("/admin/push?edit={$broadcast->id}")->assertOk()->assertSee('Change a scheduled notification');

        $this->actingAs($this->admin)->put("/admin/push/broadcasts/{$broadcast->id}", [
            'title_en' => 'Changed', 'body_en' => 'New words', 'audience' => 'everyone',
            'when' => 'later', 'scheduled_at' => '2027-01-11T20:00',
        ])->assertSessionHasNoErrors();

        expect(PushBroadcast::query()->sole()->title)->toBe(['en' => 'Changed']);

        $this->actingAs($this->admin)->post("/admin/push/broadcasts/{$broadcast->id}/cancel")->assertSessionHasNoErrors();
        $this->travelTo(CarbonImmutable::parse('2027-01-11 20:01'));
        $this->artisan('push:send-due');

        expect(fcmMessages())->toBe([])
            ->and($broadcast->fresh()->status)->toBe(PushBroadcast::CANCELLED);

        $this->actingAs($this->admin)->post("/admin/push/broadcasts/{$broadcast->id}/cancel")->assertSessionHasErrors('broadcast');
        $this->actingAs($this->admin)->put("/admin/push/broadcasts/{$broadcast->id}", [
            'title_en' => 'Again', 'body_en' => 'x', 'audience' => 'everyone',
        ])->assertSessionHasErrors('broadcast');

        expect($broadcast->fresh()->title)->toBe(['en' => 'Changed']);
    });

    it('repeats until its last day', function () {
        announce(['when' => 'later', 'scheduled_at' => '2027-01-11T19:00', 'repeat' => 'daily', 'repeat_until' => '2027-01-13']);

        foreach (['2027-01-11', '2027-01-12', '2027-01-13', '2027-01-14'] as $day) {
            $this->travelTo(CarbonImmutable::parse("{$day} 19:00:30"));
            $this->artisan('push:send-due');
        }

        expect(PushBroadcast::query()->where('status', PushBroadcast::SENT)->count())->toBe(3)
            ->and(PushBroadcast::query()->where('status', PushBroadcast::SCHEDULED)->count())->toBe(0);
    });

    it('stops a series when the waiting one is cancelled', function () {
        announce(['when' => 'later', 'scheduled_at' => '2027-01-11T19:00', 'repeat' => 'weekly']);
        $this->travelTo(CarbonImmutable::parse('2027-01-11 19:00:30'));
        $this->artisan('push:send-due');

        $next = PushBroadcast::query()->where('status', PushBroadcast::SCHEDULED)->sole();
        expect($next->scheduled_at->format('Y-m-d H:i'))->toBe('2027-01-18 19:00');

        $this->actingAs($this->admin)->post("/admin/push/broadcasts/{$next->id}/cancel");
        $this->travelTo(CarbonImmutable::parse('2027-01-25 19:00:30'));
        $this->artisan('push:send-due');

        expect(PushBroadcast::query()->where('status', PushBroadcast::SENT)->count())->toBe(1);
    });

    it('keeps a monthly message on its day of the month', function () {
        $from = CarbonImmutable::parse('2027-01-31 10:00');

        expect(PushRepeat::Monthly->next($from, $from)->toDateString())->toBe('2027-02-28')
            ->and(PushRepeat::Monthly->next($from, CarbonImmutable::parse('2027-02-28 10:00'))->toDateString())->toBe('2027-03-31')
            ->and(PushRepeat::Monthly->next($from, CarbonImmutable::parse('2027-03-31 10:00:05'))->toDateString())->toBe('2027-04-30');
    });

    it('does not send hours late, and catches up only once', function () {
        announce(['when' => 'later', 'scheduled_at' => '2027-01-11T19:00', 'repeat' => 'daily']);

        // The server was down for three days.
        $this->travelTo(CarbonImmutable::parse('2027-01-14 23:00'));
        $this->artisan('push:send-due');

        expect(fcmMessages())->toBe([])
            ->and(PushBroadcast::query()->where('status', PushBroadcast::SKIPPED)->sole()->note)->toContain('scheduler')
            ->and(PushBroadcast::query()->where('status', PushBroadcast::SCHEDULED)->sole()->scheduled_at->toDateString())->toBe('2027-01-15');
    });

    it('is not sent when its question group was switched off meanwhile', function () {
        $group = liveGroup();
        announce(['destination' => 'question_group', 'question_group_id' => $group->id, 'when' => 'later', 'scheduled_at' => '2027-01-11T19:00']);
        $group->update(['is_active' => false]);

        $this->travelTo(CarbonImmutable::parse('2027-01-11 19:01'));
        $this->artisan('push:send-due');

        expect(fcmMessages())->toBe([])
            ->and(PushBroadcast::query()->sole()->status)->toBe(PushBroadcast::SKIPPED);
    });
});

describe('the daily quiz reminder', function () {
    beforeEach(function () {
        Question::factory()->count(4)->inGrade(4)->withOptions()->create();
        AppSettings::set(AppSettings::DAILY_QUIZ_REMINDER, true);
        $this->travelTo(CarbonImmutable::parse('2027-01-11 19:00:10'));
    });

    /** Answer the first `$count` of today's set. */
    function playDaily(Student $student, int $count): void
    {
        foreach (array_slice(actingAsStudent($student)->getJson('/api/v1/daily-quiz')->json('data.questions'), 0, $count) as $question) {
            actingAsStudent($student)->postJson('/api/v1/daily-quiz/answers', [
                'question_id' => $question['id'],
                'answer' => ['option_id' => $question['options'][0]['id']],
                'time_taken_ms' => 900,
            ])->assertOk();
        }
    }

    it('is off until an administrator turns it on', function () {
        AppSettings::forget(AppSettings::DAILY_QUIZ_REMINDER);
        $this->artisan('push:daily-quiz-reminders');

        expect(fcmMessages())->toBe([]);
    });

    it('goes to a child who has not played, opens the daily quiz, and is sent once', function () {
        $this->artisan('push:daily-quiz-reminders');
        $this->travel(5)->minutes();
        $this->artisan('push:daily-quiz-reminders');
        // Even with the "already looked at everyone" note gone.
        cache()->flush();
        $this->artisan('push:daily-quiz-reminders');

        $message = fcmMessages()[0];

        expect(fcmMessages())->toHaveCount(1)
            ->and($message['notification']['body'])->toContain('Anu')->not->toContain('{names}')
            ->and($message['data']['destination'])->toBe('daily_quiz')
            ->and($message['data']['type'])->toBe('daily_quiz_reminder')
            ->and($message['data']['student_id'])->toBe((string) $this->student->id)
            // Worthless after midnight, so a phone that was off never shows it.
            ->and((int) $message['android']['ttl'])->toBeLessThanOrEqual(5 * 3600)
            ->and($message['webpush']['headers']['TTL'])->toBe(rtrim($message['android']['ttl'], 's'));
    });

    it('waits for its time, and does not go out late at night', function (string $at) {
        $this->travelTo(CarbonImmutable::parse($at));
        $this->artisan('push:daily-quiz-reminders');

        expect(fcmMessages())->toBe([]);
    })->with(['2027-01-11 18:59:59', '2027-01-11 20:31', '2027-01-12 00:10']);

    it('skips a child who has finished, not one who has only started', function () {
        $started = makeStudent(4, ['name' => 'Rahul']);
        phoneFor($started->account, 'started');

        playDaily($this->student, 2);
        playDaily($started, 1);
        $this->artisan('push:daily-quiz-reminders');

        expect(pushedTo())->toBe(['started'])
            ->and(DailyQuizAnswer::query()->count())->toBe(3);
    });

    it('sends one per family, naming only the children still to play', function () {
        $brother = siblingOf($this->student, 4, ['name' => 'Rahul']);
        $sister = siblingOf($this->student, 4, ['name' => 'Meera']);
        playDaily($sister, 2);

        $this->artisan('push:daily-quiz-reminders');
        $message = fcmMessages()[0];

        expect(fcmMessages())->toHaveCount(1)
            ->and($message['notification']['body'])->toContain('Anu, Rahul')->not->toContain('Meera')
            ->and(explode(',', $message['data']['student_ids']))->toEqualCanonicalizing([(string) $this->student->id, (string) $brother->id])
            ->and($message['data'])->not->toHaveKey('student_id');
    });

    it('skips a child with no daily quiz to play', function () {
        $noQuestions = makeStudent(4, ['medium_preference' => 'en']);
        phoneFor($noQuestions->account, 'no-quiz');
        Question::query()->update(['medium' => 'ml']);

        $this->artisan('push:daily-quiz-reminders');

        expect(pushedTo())->toBe(['anu-phone']);
    });

    it('reminds a family with no plan, who may still play the daily quiz', function () {
        subscriptionOf($this->student)->update(['ends_at' => now()->subDay()]);
        $this->artisan('push:daily-quiz-reminders');

        expect(pushedTo())->toBe(['anu-phone']);
    });

    it('writes nothing for a family with no phone or browser to push to', function () {
        $other = makeStudent(4);
        $this->artisan('push:daily-quiz-reminders');

        expect($other->account->notifications()->count())->toBe(0);
    });

    it('goes again the next day, and the inbox keeps only the latest', function () {
        $this->artisan('push:daily-quiz-reminders');
        $this->travelTo(CarbonImmutable::parse('2027-01-12 19:00:10'));
        $this->artisan('push:daily-quiz-reminders');

        expect(fcmMessages())->toHaveCount(2)
            ->and($this->account->notifications()->count())->toBe(1)
            ->and(DB::table('daily_quiz_reminders')->count())->toBe(2)
            ->and(DailyQuiz::query()->count())->toBe(2);
    });

    it('takes its time and wording from the panel', function () {
        phoneFor($this->account, 'ml-phone', 'ml');

        $save = fn (array $with = []) => $this->actingAs($this->admin)->put('/admin/push/reminder', [
            'reminder_enabled' => '1', 'reminder_time' => '20:15',
            'reminder_title_en' => 'Quiz!', 'reminder_title_ml' => 'ക്വിസ്!',
            'reminder_body_en' => '{names}, come and play', 'reminder_body_ml' => 'വരൂ, {names}', ...$with,
        ]);

        $save(['reminder_time' => '23:30'])->assertSessionHasErrors('reminder_time');
        $save()->assertSessionHasNoErrors();

        $this->artisan('push:daily-quiz-reminders');
        expect(fcmMessages())->toBe([]);

        $this->travelTo(CarbonImmutable::parse('2027-01-11 20:15:05'));
        $this->artisan('push:daily-quiz-reminders');
        $bodies = collect(fcmMessages())->mapWithKeys(fn ($m) => [$m['token'] => $m['notification']['body']]);

        expect($bodies['anu-phone'])->toBe('Anu, come and play')
            ->and($bodies['ml-phone'])->toBe('വരൂ, Anu');
    });
});

it('is all for administrators only', function () {
    $editor = User::factory()->create();
    $editor->assignRole('content_editor');
    announce(['when' => 'later', 'scheduled_at' => '2027-01-11T19:30']);
    $id = PushBroadcast::query()->sole()->id;

    $this->actingAs($editor)->put('/admin/push/reminder')->assertForbidden();
    $this->actingAs($editor)->post("/admin/push/broadcasts/{$id}/cancel")->assertForbidden();
    $this->actingAs($editor)->put("/admin/push/broadcasts/{$id}")->assertForbidden();
});

it('lists every destination in the panel exactly once', function () {
    $listed = array_merge(...array_values(array_map(array_keys(...), PushDestination::grouped())));

    expect($listed)->toEqualCanonicalizing(PushDestination::values());
});
