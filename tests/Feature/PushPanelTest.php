<?php

declare(strict_types=1);

use App\Actions\SendDuePushBroadcasts;
use App\Actions\SendScheduledPushNow;
use App\Enums\PushMoment;
use App\Jobs\DeliverPushBroadcast;
use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Models\PushTemplate;
use App\Models\QuestionGroup;
use App\Models\User;
use App\Support\PushCredentials;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;

/*
| System -> Push notifications: its tabs, sending a scheduled notification now,
| never sending one twice, and the saved templates.
*/

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->travelTo(CarbonImmutable::parse('2027-01-11 18:00'));
    PushCredentials::store(fakeServiceAccount(), null);
    fakeFcm();

    $this->admin = User::factory()->admin()->create();
    $this->student = makeStudent(4, ['name' => 'Anu']);
    DeviceToken::query()->create(['user_id' => $this->student->account->id, 'token' => 'anu-phone', 'platform' => 'android', 'locale' => 'en']);
});

/** @param  array<string, mixed>  $with */
function composePush(array $with = []): TestResponse
{
    return test()->actingAs(test()->admin)->post('/admin/push/broadcasts', [
        'title_en' => 'Hello', 'body_en' => 'A message', 'audience' => 'everyone', 'when' => 'now', ...$with,
    ]);
}

/** @param  array<string, mixed>  $with */
function schedulePush(string $at = '2027-01-12T10:00', array $with = []): PushBroadcast
{
    composePush(['when' => 'later', 'scheduled_at' => $at, ...$with])->assertSessionHasNoErrors();

    return PushBroadcast::query()->where('status', PushBroadcast::SCHEDULED)->latest('id')->firstOrFail();
}

function pressSendNow(PushBroadcast $broadcast): TestResponse
{
    return test()->actingAs(test()->admin)->post("/admin/push/broadcasts/{$broadcast->id}/send-now");
}

describe('the tabs', function () {
    it('shows each one, with the connection last', function () {
        $this->actingAs($this->admin);

        $this->get('/admin/push')->assertOk()->assertSee('Send a notification now')
            ->assertSeeInOrder(['Send now', 'Scheduled', 'Daily quiz reminder', 'Templates', 'Sent', 'Connection']);

        foreach ([
            'send' => 'Send a notification now',
            'scheduled' => 'Schedule a notification',
            'reminder' => 'Send it every day',
            'templates' => 'New template',
            'sent' => 'Nothing sent yet',
            'connection' => 'school-quiz-test',
            'nonsense' => 'Send a notification now',
        ] as $tab => $text) {
            $this->get("/admin/push?tab={$tab}")->assertOk()->assertSee($text);
        }
    });

    it('shows the Firebase details on the connection tab only, and never the key', function () {
        $this->actingAs($this->admin);
        $this->get('/admin/push?tab=send')->assertDontSee('school-quiz-test');
        $this->get('/admin/push?tab=connection')->assertSee('school-quiz-test')->assertDontSee('PRIVATE KEY');
    });

    it('keeps its place after a save', function () {
        composePush()->assertRedirect('/admin/push?tab=send');
        composePush(['when' => 'later', 'scheduled_at' => '2027-01-12T10:00'])->assertRedirect('/admin/push?tab=scheduled');
        $waiting = PushBroadcast::query()->where('status', PushBroadcast::SCHEDULED)->sole();
        pressSendNow($waiting)->assertRedirect('/admin/push?tab=scheduled');

        $this->put('/admin/push/reminder', [
            'reminder_enabled' => '0', 'reminder_time' => '19:00', 'reminder_title_en' => 'T', 'reminder_body_en' => 'B',
        ])->assertRedirect('/admin/push?tab=reminder');
        $this->post('/admin/push/check')->assertRedirect('/admin/push?tab=connection');
        $this->delete('/admin/push/credentials')->assertRedirect('/admin/push?tab=connection');
    });

    it('comes back to the same tab with what was typed when something is wrong', function () {
        composePush(['title_en' => '', 'body_en' => 'Kept words'])
            ->assertSessionHasErrors('title_en')->assertRedirect('/admin/push?tab=send');
        $this->get('/admin/push?tab=send')->assertSee('Kept words');

        composePush(['when' => 'later'])->assertSessionHasErrors('scheduled_at')->assertRedirect('/admin/push?tab=scheduled');
        $this->put('/admin/push/reminder', ['reminder_time' => '03:00'])->assertSessionHasErrors()->assertRedirect('/admin/push?tab=reminder');
        $this->put('/admin/push/credentials', ['credentials_json' => '{}'])->assertSessionHasErrors()->assertRedirect('/admin/push?tab=connection');

        $waiting = schedulePush();
        $this->put("/admin/push/broadcasts/{$waiting->id}", ['audience' => 'everyone', 'when' => 'later'])
            ->assertSessionHasErrors('title_en')->assertRedirect("/admin/push?tab=scheduled&edit={$waiting->id}");
    });

    it('is all for administrators only', function () {
        $editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
        $waiting = schedulePush();
        $template = PushTemplate::query()->firstOrFail();
        $this->actingAs($editor);

        foreach (['send', 'scheduled', 'reminder', 'templates', 'sent', 'connection'] as $tab) {
            $this->get("/admin/push?tab={$tab}")->assertForbidden();
        }

        $this->post("/admin/push/broadcasts/{$waiting->id}/send-now")->assertForbidden();
        $this->get('/admin/push/templates/create')->assertForbidden();
        $this->post('/admin/push/templates')->assertForbidden();
        $this->put("/admin/push/templates/{$template->id}")->assertForbidden();
        $this->patch("/admin/push/templates/{$template->id}")->assertForbidden();

        expect(fcmMessages())->toBe([]);
    });
});

describe('send now on a scheduled one', function () {
    it('sends a one-time notification, which is then no longer waiting', function () {
        $waiting = schedulePush();
        pressSendNow($waiting)->assertSessionHasNoErrors()->assertSessionHas('status', fn (string $s): bool => str_contains($s, '1 family'));

        expect(fcmMessages())->toHaveCount(1)
            ->and($waiting->fresh()->status)->toBe(PushBroadcast::SENT)
            // The history shows when it went out, not when it would have.
            ->and($waiting->fresh()->scheduled_at->format('Y-m-d H:i'))->toBe('2027-01-11 18:00');

        // Neither a second press nor its old time sends it again.
        pressSendNow($waiting)->assertSessionHasErrors('broadcast');
        $this->travelTo(CarbonImmutable::parse('2027-01-12 10:00:20'));
        $this->artisan('push:send-due');

        expect(fcmMessages())->toHaveCount(1);
    });

    it('sends a repeating one once, and leaves its schedule as it was', function () {
        $waiting = schedulePush(with: ['repeat' => 'daily', 'repeat_until' => '2027-01-13']);
        pressSendNow($waiting)->assertSessionHasNoErrors();

        $copy = PushBroadcast::query()->where('sent_from_id', $waiting->id)->sole();

        expect(fcmMessages())->toHaveCount(1)
            ->and($copy->status)->toBe(PushBroadcast::SENT)
            ->and($copy->repeat)->toBeNull()
            ->and($waiting->fresh()->status)->toBe(PushBroadcast::SCHEDULED)
            ->and($waiting->fresh()->scheduled_at->format('Y-m-d H:i'))->toBe('2027-01-12 10:00');

        foreach (['2027-01-12', '2027-01-13', '2027-01-14'] as $day) {
            $this->travelTo(CarbonImmutable::parse("{$day} 10:00:20"));
            $this->artisan('push:send-due');
        }

        expect(fcmMessages())->toHaveCount(3);
    });

    it('does not send a repeating one twice on a double click, but does later', function () {
        $waiting = schedulePush(with: ['repeat' => 'daily']);

        pressSendNow($waiting)->assertSessionHasNoErrors();
        pressSendNow($waiting)->assertSessionHasErrors('broadcast');
        expect(fcmMessages())->toHaveCount(1);

        $this->travel(6)->minutes();
        pressSendNow($waiting)->assertSessionHasNoErrors();
        expect(fcmMessages())->toHaveCount(2);
    });

    it('counts as this time\'s send when its own time is minutes away or has just come', function (string $at) {
        $waiting = schedulePush('2027-01-12T10:00', ['repeat' => 'daily']);
        $this->travelTo(CarbonImmutable::parse($at));

        // Pressed first, then the scheduler's run of the same moment.
        pressSendNow($waiting)->assertSessionHasNoErrors();
        $this->artisan('push:send-due');
        $this->travelTo(CarbonImmutable::parse('2027-01-12 10:01'));
        $this->artisan('push:send-due');

        expect(fcmMessages())->toHaveCount(1)
            ->and(PushBroadcast::query()->where('status', PushBroadcast::SCHEDULED)->sole()->scheduled_at->format('Y-m-d H:i'))
            ->toBe('2027-01-13 10:00');
    })->with(['2027-01-12 09:57', '2027-01-12 10:00:05']);

    it('comes too late once the scheduler has taken it', function () {
        $waiting = schedulePush('2027-01-12T10:00', ['repeat' => 'daily']);
        $this->travelTo(CarbonImmutable::parse('2027-01-12 10:00:05'));

        app(SendDuePushBroadcasts::class)();

        expect(fn () => app(SendScheduledPushNow::class)($waiting, $this->admin))->toThrow(ValidationException::class)
            ->and(fcmMessages())->toHaveCount(1);
    });

    it('delivers a queued notification once, however many times the job runs', function () {
        Queue::fake();
        composePush();
        $id = PushBroadcast::query()->sole()->id;

        (new DeliverPushBroadcast($id))->handle();
        (new DeliverPushBroadcast($id))->handle();

        expect($this->student->account->notifications()->count())->toBe(1);
    });

    it('is refused, and keeps waiting, when its question group is not live yet', function () {
        $group = QuestionGroup::factory()->inGrade(4)->create();
        $waiting = PushBroadcast::query()->create([
            'title' => ['en' => 'T'], 'body' => ['en' => 'B'], 'destination' => 'question_group', 'destination_id' => $group->id,
            'status' => PushBroadcast::SCHEDULED, 'scheduled_at' => '2027-01-12 10:00',
        ]);
        $group->update(['is_active' => false]);

        pressSendNow($waiting)->assertSessionHasErrors('broadcast');
        expect(fcmMessages())->toBe([])->and($waiting->fresh()->status)->toBe(PushBroadcast::SCHEDULED);
    });
});

describe('a new one', function () {
    it('goes out once when the form is submitted twice', function () {
        composePush()->assertSessionHasNoErrors();
        composePush()->assertSessionHasErrors('broadcast');

        expect(fcmMessages())->toHaveCount(1)->and(PushBroadcast::query()->count())->toBe(1);

        // Other words, other people or a few minutes later: a new one.
        composePush(['title_en' => 'Hello again'])->assertSessionHasNoErrors();
        composePush(['medium' => 'ml'])->assertSessionHasNoErrors();
        $this->travel(6)->minutes();
        composePush()->assertSessionHasNoErrors();

        expect(PushBroadcast::query()->count())->toBe(4);
    });

    it('is scheduled once when the form is submitted twice, and again after it was cancelled', function () {
        $waiting = schedulePush(with: ['title_ml' => 'ഹലോ', 'repeat' => 'weekly', 'repeat_until' => '2027-03-01']);
        composePush(['title_ml' => 'ഹലോ', 'when' => 'later', 'scheduled_at' => '2027-01-12T10:00', 'repeat' => 'weekly', 'repeat_until' => '2027-03-01'])
            ->assertSessionHasErrors('broadcast');
        expect(PushBroadcast::query()->count())->toBe(1);

        $this->post("/admin/push/broadcasts/{$waiting->id}/cancel")->assertSessionHasNoErrors();
        expect(schedulePush(with: ['title_ml' => 'ഹലോ', 'repeat' => 'weekly', 'repeat_until' => '2027-03-01'])->id)->not->toBe($waiting->id);
    });

    it('is limited to a number a minute, send now included', function () {
        config(['quiz.push.sends_per_minute' => 2]);

        $waiting = schedulePush();
        composePush()->assertSessionHasNoErrors();
        composePush(['title_en' => 'Third'])->assertSessionHasErrors('broadcast');
        pressSendNow($waiting)->assertSessionHasErrors('broadcast');
        expect(fcmMessages())->toHaveCount(1)->and($waiting->fresh()->status)->toBe(PushBroadcast::SCHEDULED);

        $this->travel(61)->seconds();
        pressSendNow($waiting)->assertSessionHasNoErrors();
    });
});

describe('templates', function () {
    it('come with a starter set in both languages that fits a phone', function () {
        $templates = PushTemplate::query()->get();

        // Every moment is covered.
        expect($templates->pluck('moment')->unique()->map->value->values()->all())
            ->toEqualCanonicalizing(array_values(array_diff(PushMoment::values(), ['other'])));

        foreach ($templates as $template) {
            foreach (['ml', 'en'] as $language) {
                expect(grapheme_strlen($template->title[$language]))->toBeLessThanOrEqual(45, $template->key)
                    ->and(mb_strlen($template->title[$language]))->toBeLessThanOrEqual(config('quiz.push.title_max'), $template->key)
                    ->and(mb_strlen($template->body[$language]))->toBeLessThanOrEqual(110, $template->key);
            }

            expect($template->title['ml'].$template->body['ml'])->toMatch('/\p{Malayalam}/u')
                ->and($template->title['en'].$template->body['en'])->not->toMatch('/\p{Malayalam}/u');
        }
    });

    it('can be added, changed and switched off', function () {
        $this->actingAs($this->admin);
        $form = ['title_ml' => 'വാ കളിക്കാം', 'title_en' => '', 'body_ml' => 'ഒരു ക്വിസ്', 'body_en' => '', 'moment' => 'evening', 'destination' => 'daily_quiz', 'is_active' => '1'];

        $this->get('/admin/push/templates/create')->assertOk();
        $this->post('/admin/push/templates', $form)->assertSessionHasNoErrors()->assertRedirect('/admin/push?tab=templates');

        $template = PushTemplate::query()->latest('id')->firstOrFail();
        expect($template->title)->toBe(['ml' => 'വാ കളിക്കാം'])->and($template->updated_by)->toBe($this->admin->id);

        $this->get("/admin/push/templates/{$template->id}/edit")->assertOk()->assertSee('വാ കളിക്കാം');
        $this->put("/admin/push/templates/{$template->id}", [...$form, 'title_en' => 'Come and play'])->assertSessionHasNoErrors();
        expect($template->fresh()->title)->toBe(['en' => 'Come and play', 'ml' => 'വാ കളിക്കാം']);

        $this->get('/admin/push?tab=send')->assertSee('വാ കളിക്കാം');
        $this->patch("/admin/push/templates/{$template->id}", ['is_active' => '0'])->assertRedirect('/admin/push?tab=templates');
        $this->get('/admin/push?tab=send')->assertDontSee('വാ കളിക്കാം');
        $this->get('/admin/push?tab=templates')->assertSee('വാ കളിക്കാം');
    });

    it('needs words, and may not open a question group', function () {
        $this->actingAs($this->admin)->post('/admin/push/templates', ['moment' => 'play', 'destination' => 'question_group', 'is_active' => '1'])
            ->assertSessionHasErrors(['title_en', 'body_en', 'destination']);
        $this->post('/admin/push/templates', ['title_en' => str_repeat('a', 66), 'body_en' => 'x', 'moment' => 'nonsense', 'destination' => 'home', 'is_active' => '1'])
            ->assertSessionHasErrors(['title_en', 'moment']);
    });

    it('fill in the form, on both tabs, and are not changed by using them', function () {
        $template = PushTemplate::query()->where('key', 'daily_hot')->sole();
        $this->actingAs($this->admin);

        foreach (['send', 'scheduled'] as $tab) {
            $page = $this->get("/admin/push?tab={$tab}&template={$template->id}")->assertOk();
            $page->assertSee('value="'.e($template->title['ml']).'"', false)
                ->assertSee('<option value="daily_quiz" selected>', false);
        }

        composePush([...$template->fields(), 'title_en' => 'My own words'])->assertSessionHasNoErrors();
        expect($template->fresh()->title)->toEqual($template->title)
            ->and(fcmMessages()[0]['data']['destination'])->toBe('daily_quiz');
    });
});
