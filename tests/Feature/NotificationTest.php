<?php

declare(strict_types=1);

use App\Models\Badge;
use App\Models\DeviceToken;
use App\Models\Student;
use App\Models\User;
use App\Notifications\BadgeEarned;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->student = makeStudent(4);
    $this->account = $this->student->account;
});

describe('devices', function () {
    it('registers a device against the account', function () {
        $response = actingAsStudent($this->student)->postJson('/api/v1/devices', [
            'token' => 'fcm-token-abc',
            'platform' => 'android',
        ]);

        expect($response)->toBeSuccessEnvelope();

        $this->assertDatabaseHas('device_tokens', [
            'user_id' => $this->account->id,
            'token' => 'fcm-token-abc',
            'platform' => 'android',
        ]);
    });

    it('is idempotent, because the app registers on every launch', function () {
        foreach ([1, 2, 3] as $ignored) {
            actingAsStudent($this->student)->postJson('/api/v1/devices', [
                'token' => 'fcm-token-abc',
                'platform' => 'android',
            ])->assertOk();
        }

        expect(DeviceToken::query()->where('token', 'fcm-token-abc')->count())->toBe(1);
    });

    it('moves a device to whoever is signed in now', function () {
        // A phone that changes hands must stop pushing the previous child's
        // results to its new owner.
        $other = makeStudent(6);

        actingAsStudent($other)->postJson('/api/v1/devices', [
            'token' => 'shared-phone', 'platform' => 'ios',
        ])->assertOk();

        actingAsStudent($this->student)->postJson('/api/v1/devices', [
            'token' => 'shared-phone', 'platform' => 'ios',
        ])->assertOk();

        expect(DeviceToken::query()->where('token', 'shared-phone')->count())->toBe(1)
            ->and(DeviceToken::query()->where('token', 'shared-phone')->value('user_id'))
            ->toBe($this->account->id);
    });

    it('unregisters only the caller own device', function () {
        $other = makeStudent(6);

        actingAsStudent($other)->postJson('/api/v1/devices', [
            'token' => 'theirs', 'platform' => 'android',
        ])->assertOk();

        // A leaked token must not be usable to silence somebody else's phone.
        actingAsStudent($this->student)->deleteJson('/api/v1/devices', ['token' => 'theirs'])
            ->assertOk();

        $this->assertDatabaseHas('device_tokens', ['token' => 'theirs']);
    });

    it('rejects an unknown platform', function () {
        expect(actingAsStudent($this->student)->postJson('/api/v1/devices', [
            'token' => 'abc', 'platform' => 'blackberry',
        ]))->toBeErrorEnvelope('VALIDATION_ERROR');
    });
});

/** Badges are pure data, so a test makes one the same way an admin would. */
function makeBadge(string $code = 'starter', array $criteria = ['type' => 'total_answered', 'value' => 1]): Badge
{
    return Badge::query()->create([
        'code' => $code,
        'name' => ['ml' => 'തുടക്കം', 'en' => 'Getting started'],
        'description' => ['ml' => 'ആദ്യ ഉത്തരം', 'en' => 'Your first answer'],
        'icon' => 'star',
        'criteria' => $criteria,
        'order' => 1,
        'is_active' => true,
    ]);
}

describe('the inbox', function () {
    beforeEach(function () {
        $this->badge = makeBadge();
        $this->account->notify(new BadgeEarned($this->student, $this->badge));
    });

    it('lists the account notifications', function () {
        $response = actingAsStudent($this->student)->getJson('/api/v1/notifications');

        expect($response)->toBePaginatedEnvelope();

        $first = $response->json('data.0');

        expect($first['type'])->toBe('badge_earned')
            ->and($first['student_id'])->toBe($this->student->id)
            ->and($first['is_read'])->toBeFalse()
            // Resolved to one language, not handed over as {"ml": ..., "en": ...}.
            ->and($first['title'])->toBeString();
    });

    it('stores both languages and renders the one asked for', function () {
        $student = makeStudent(4, ['medium_preference' => 'ml']);
        $student->account->notify(new BadgeEarned($student, $this->badge));

        $default = actingAsStudent($student)->getJson('/api/v1/notifications')->json('data.0.title');

        $inMalayalam = actingAsStudent($student)
            ->getJson('/api/v1/notifications', ['Accept-Language' => 'ml'])
            ->json('data.0.title');

        // Written once in both languages, resolved on read - so the same row
        // serves a child and a parent who do not share a device language. The
        // child's MEDIUM plays no part; that decides their questions.
        expect($default)->toBe('New badge!')
            ->and($inMalayalam)->not->toBe($default);
    });

    it('never shows another account inbox', function () {
        $stranger = makeStudent(4);

        expect(actingAsStudent($stranger)->getJson('/api/v1/notifications')->json('data'))
            ->toBeEmpty();
    });

    it('counts the unread ones', function () {
        expect(actingAsStudent($this->student)->getJson('/api/v1/notifications/unread-count')
            ->json('data.unread_count'))->toBe(1);
    });

    it('marks one as read', function () {
        $id = actingAsStudent($this->student)->getJson('/api/v1/notifications')->json('data.0.id');

        $response = actingAsStudent($this->student)->postJson("/api/v1/notifications/{$id}/read");

        expect($response)->toBeSuccessEnvelope()
            ->and($response->json('data.is_read'))->toBeTrue()
            ->and(actingAsStudent($this->student)->getJson('/api/v1/notifications/unread-count')
                ->json('data.unread_count'))->toBe(0);
    });

    it('refuses to mark another account notification as read', function () {
        $id = actingAsStudent($this->student)->getJson('/api/v1/notifications')->json('data.0.id');

        $stranger = makeStudent(4);

        expect(actingAsStudent($stranger)->postJson("/api/v1/notifications/{$id}/read"))
            ->toBeErrorEnvelope('NOT_FOUND');
    });

    it('marks everything read at once', function () {
        $this->account->notify(new BadgeEarned($this->student, $this->badge));

        actingAsStudent($this->student)->postJson('/api/v1/notifications/read-all')->assertOk();

        expect(actingAsStudent($this->student)->getJson('/api/v1/notifications/unread-count')
            ->json('data.unread_count'))->toBe(0);
    });

    it('filters down to one child', function () {
        // A parent with two children wants one inbox, but also wants to see just
        // one of them.
        $sibling = Student::factory()->forAccount($this->account)->inGrade(6)->create();
        $this->account->notify(new BadgeEarned($sibling, $this->badge));

        $all = actingAsStudent($this->student)->getJson('/api/v1/notifications');
        $filtered = actingAsStudent($this->student)
            ->getJson("/api/v1/notifications?student_id={$sibling->id}");

        expect($all->json('meta.total'))->toBe(2)
            ->and($filtered->json('meta.total'))->toBe(1)
            ->and($filtered->json('data.0.student_id'))->toBe($sibling->id);
    });

    it('shows the unread ones first', function () {
        $id = actingAsStudent($this->student)->getJson('/api/v1/notifications')->json('data.0.id');
        actingAsStudent($this->student)->postJson("/api/v1/notifications/{$id}/read")->assertOk();

        $this->account->notify(new BadgeEarned($this->student, $this->badge));

        expect(actingAsStudent($this->student)->getJson('/api/v1/notifications')->json('data.0.is_read'))
            ->toBeFalse();
    });
});

describe('what produces a notification', function () {
    it('files a badge in the inbox when it is earned', function () {
        makeBadge('first_answer');

        App\Models\Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions()->create();

        $question = actingAsStudent($this->student)->getJson('/api/v1/feed/next')->json('data.0');

        actingAsStudent($this->student)->postJson('/api/v1/answers', [
            'question_id' => $question['id'],
            'answer' => ['option_ids' => [$question['options'][0]['id']]],
        ])->assertOk();

        $inbox = actingAsStudent($this->student)->getJson('/api/v1/notifications')->json('data');

        // The point of the inbox: the celebration survives the app being closed.
        expect(collect($inbox)->pluck('type'))->toContain('badge_earned');
    });
});
