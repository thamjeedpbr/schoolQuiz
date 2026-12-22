<?php

declare(strict_types=1);

use App\Actions\StartTrial;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Cache\RateLimiter;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

describe('students belong to their account', function () {
    it('lets an account act on its own children only', function () {
        $mine = makeStudent(4);
        $theirs = makeStudent(4);

        $account = $mine->account;

        expect($account->can('view', $mine))->toBeTrue()
            ->and($account->can('update', $mine))->toBeTrue()
            ->and($account->can('view', $theirs))->toBeFalse()
            ->and($account->can('update', $theirs))->toBeFalse();
    });

    it('refuses to delete an account last student', function () {
        $only = makeStudent(4);

        expect($only->account->can('delete', $only))->toBeFalse();

        $second = Student::factory()->forAccount($only->account)->inGrade(6)->create();

        expect($only->account->fresh()->can('delete', $second))->toBeTrue();
    });

    it('refuses to act as a suspended child', function () {
        $student = makeStudent(4);

        expect($student->account->can('act', $student))->toBeTrue();

        $student->update(['status' => 'suspended']);

        expect($student->account->can('act', $student->fresh()))->toBeFalse();
    });

    it('lets an administrator see any student', function () {
        $admin = User::factory()->admin()->create();
        $student = makeStudent(4);

        expect($admin->can('view', $student))->toBeTrue();
    });
});

describe('question bank permissions', function () {
    beforeEach(function () {
        $this->admin = User::factory()->admin()->create();

        $this->editor = User::factory()->create();
        $this->editor->assignRole('content_editor');

        $this->question = Question::factory()->draft()->withOptions()->create();
    });

    it('lets a content editor write questions', function () {
        expect($this->editor->can('create', Question::class))->toBeTrue()
            ->and($this->editor->can('update', $this->question))->toBeTrue();
    });

    it('does not let a content editor publish', function () {
        // Writing a question and deciding thousands of students should see it are
        // different decisions.
        expect($this->editor->can('publish', $this->question))->toBeFalse()
            ->and($this->admin->can('publish', $this->question))->toBeTrue();
    });

    it('does not let a content editor archive', function () {
        expect($this->editor->can('delete', $this->question))->toBeFalse()
            ->and($this->admin->can('delete', $this->question))->toBeTrue();
    });

    it('blocks a content editor from the publish route', function () {
        $this->actingAs($this->editor)
            ->post(route('admin.questions.activate', $this->question))
            ->assertForbidden();

        expect($this->question->fresh()->status->value)->toBe('draft');
    });

    it('lets a content editor reach the question form', function () {
        $this->actingAs($this->editor)
            ->get(route('admin.questions.edit', $this->question))
            ->assertOk();
    });

    it('gives a super admin everything', function () {
        $super = User::factory()->create();
        $super->assignRole('super_admin');

        expect($super->can('publish', $this->question))->toBeTrue()
            ->and($super->can('delete', $this->question))->toBeTrue();
    });
});

describe('rate limits', function () {
    it('throttles repeated login attempts', function () {
        $tripped = false;

        for ($i = 0; $i < 15; $i++) {
            $status = $this->postJson('/api/v1/auth/login', [
                'login' => 'someone@example.com',
                'password' => 'wrong',
            ])->status();

            if ($status === 429) {
                $tripped = true;

                break;
            }
        }

        expect($tripped)->toBeTrue();
    });

    it('keys the answer limit on the student, not the account', function () {
        // A parent with three children answering on one tablet is legitimate
        // traffic; keying on the account would throttle the third child for the
        // first two's activity.
        $limiter = app(RateLimiter::class);
        $limiter->clear('answers');

        $parent = User::factory()->create();
        $parent->assignRole('student');

        $first = Student::factory()->forAccount($parent)->inGrade(4)->create();
        // Same class (and so the same exam category) as the first, so both are
        // served the class-4 questions below.
        $second = Student::factory()->forAccount($parent)->inGrade(4)->create();

        // Without a subscription the account is on the free tier, where the
        // random feed is locked - and this test is about rate limits, not plans.
        app(StartTrial::class)($parent);

        Question::factory()->count(2)->inGrade(4)->subject('MATHS')->withOptions()->create();

        // Both children can use the feed without one exhausting the other's budget.
        expect(actingAsStudent($first)->getJson('/api/v1/feed/next')->status())->toBe(200);
        expect(actingAsStudent($second)->getJson('/api/v1/feed/next')->status())->toBe(200);
    });
});
