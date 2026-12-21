<?php

declare(strict_types=1);

use App\Enums\Medium;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| Photos on read-and-answer sets, questions written for one set only, and the
| subject-wise filter on the set listing.
*/

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    Storage::fake(config('media-library.disk_name'));

    $this->admin = User::factory()->admin()->create();
});

/** A live set with one answerable question in it, so the listing shows it. */
function liveSet(array $state = [], ?QuestionGroup $group = null): QuestionGroup
{
    $group ??= QuestionGroup::factory()->create($state);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
    $group->questions()->attach($question->id, ['order' => 0]);

    return $group->refresh();
}

function groupPayload(QuestionGroup $group, array $extra = []): array
{
    return [
        'type' => $group->type->value,
        'medium' => $group->medium->value,
        'name' => $group->name,
        'reference_text' => $group->reference_text,
        'order' => 0,
        'is_active' => true,
        ...$extra,
    ];
}

it('uploads photos to a read-and-answer set and serves them in order', function () {
    $group = liveSet(group: QuestionGroup::factory()->readAndAnswer()->create());

    $this->actingAs($this->admin)
        ->put(route('admin.question-groups.update', $group), groupPayload($group, [
            'photos' => [
                UploadedFile::fake()->image('one.jpg'),
                UploadedFile::fake()->image('two.png'),
            ],
        ]))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect($group->refresh()->getMedia(QuestionGroup::PHOTOS))->toHaveCount(2);

    $photos = actingAsStudent(makeStudent(4))
        ->getJson("/api/v1/question-groups/{$group->id}")
        ->assertOk()
        ->json('data.photos');

    expect($photos)->toHaveCount(2)
        ->and($photos[0]['url'])->toContain('one')
        ->and($photos[1]['url'])->toContain('two');
});

it('refuses photos on a plain quiz set', function () {
    $group = QuestionGroup::factory()->create();

    $this->actingAs($this->admin)
        ->put(route('admin.question-groups.update', $group), groupPayload($group, [
            'photos' => [UploadedFile::fake()->image('one.jpg')],
        ]))
        ->assertSessionHasErrors('photos');

    expect($group->refresh()->getMedia(QuestionGroup::PHOTOS))->toHaveCount(0);
});

it('sends no photos for a set that is not read-and-answer', function () {
    $group = liveSet();
    $group->addMedia(UploadedFile::fake()->image('left-over.jpg'))->toMediaCollection(QuestionGroup::PHOTOS);

    actingAsStudent(makeStudent(4))
        ->getJson("/api/v1/question-groups/{$group->id}")
        ->assertOk()
        ->assertJsonPath('data.photos', []);
});

it('caps the number of photos on a set', function () {
    $group = QuestionGroup::factory()->readAndAnswer()->create();

    $files = array_map(
        fn (int $i) => UploadedFile::fake()->image("p{$i}.jpg"),
        range(1, QuestionGroup::MAX_PHOTOS + 1),
    );

    $this->actingAs($this->admin)
        ->put(route('admin.question-groups.update', $group), groupPayload($group, ['photos' => $files]))
        ->assertSessionHasErrors('photos');
});

it('removes one photo and only from its own set', function () {
    $group = QuestionGroup::factory()->readAndAnswer()->create();
    $other = QuestionGroup::factory()->readAndAnswer()->create();

    $mine = $group->addMedia(UploadedFile::fake()->image('a.jpg'))->toMediaCollection(QuestionGroup::PHOTOS);
    $theirs = $other->addMedia(UploadedFile::fake()->image('b.jpg'))->toMediaCollection(QuestionGroup::PHOTOS);

    // Someone else's media id through this set's route does nothing.
    $this->actingAs($this->admin)
        ->delete(route('admin.question-groups.photos.destroy', [$group, $theirs->id]))
        ->assertRedirect();

    expect($other->refresh()->getMedia(QuestionGroup::PHOTOS))->toHaveCount(1);

    $this->actingAs($this->admin)
        ->delete(route('admin.question-groups.photos.destroy', [$group, $mine->id]))
        ->assertRedirect();

    expect($group->refresh()->getMedia(QuestionGroup::PHOTOS))->toHaveCount(0);
});

it('writes a question for one set only, appended to its order, and returns to the set', function () {
    $subject = Subject::query()->where('code', 'MATHS')->firstOrFail();
    $group = QuestionGroup::factory()->readAndAnswer()->create([
        'medium' => Medium::English,
        'subject_id' => $subject->id,
    ]);
    $existing = Question::factory()->medium(Medium::English)->create();
    $group->questions()->attach($existing->id, ['order' => 5]);

    // The form opens pre-filled from the set.
    $this->actingAs($this->admin)
        ->get(route('admin.questions.create', ['group' => $group->id]))
        ->assertOk()
        ->assertSee('Writing a question for')
        ->assertSee('name="return_to_group" value="'.$group->id.'"', false);

    $this->actingAs($this->admin)
        ->post(route('admin.questions.store'), [
            'medium' => 'en',
            'subject_id' => $subject->id,
            'type' => 'mcq',
            'difficulty' => 'easy',
            'status' => 'draft',
            'body' => 'What did the kingfisher wait on?',
            'options' => [
                ['body' => 'A low branch', 'is_correct' => 1],
                ['body' => 'A rock', 'is_correct' => 0],
            ],
            'is_general' => 0,
            'groups_shown' => 1,
            'question_group_id' => $group->id,
            'return_to_group' => $group->id,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('admin.question-groups.edit', $group));

    $question = Question::query()->where('body', 'What did the kingfisher wait on?')->firstOrFail();

    expect($question->is_general)->toBeFalse()
        ->and($group->questions()->pluck('questions.id')->last())->toBe($question->id)
        ->and((int) $group->questions()->whereKey($question->id)->first()->pivot->order)->toBe(6);
});

it('filters the set listing by subject and says which subject each set is', function () {
    $maths = Subject::query()->where('code', 'MATHS')->firstOrFail();
    $other = Subject::query()->where('code', '!=', 'MATHS')->firstOrFail();

    $mathsSet = liveSet(['subject_id' => $maths->id]);
    liveSet(['subject_id' => $other->id]);

    $student = makeStudent(4);

    $all = actingAsStudent($student)->getJson('/api/v1/question-groups')->assertOk();
    expect($all->json('data'))->toHaveCount(2)
        ->and(collect($all->json('data'))->pluck('subject.id')->sort()->values()->all())
        ->toBe(collect([$maths->id, $other->id])->sort()->values()->all());

    $filtered = actingAsStudent($student)
        ->getJson("/api/v1/question-groups?subject_id={$maths->id}")
        ->assertOk();

    expect($filtered->json('data'))->toHaveCount(1)
        ->and($filtered->json('data.0.id'))->toBe($mathsSet->id)
        ->and($filtered->json('data.0.subject.name'))->not->toBeNull();
});

it('filters the admin set listing by subject', function () {
    $maths = Subject::query()->where('code', 'MATHS')->firstOrFail();
    QuestionGroup::factory()->create(['subject_id' => $maths->id, 'name' => 'Maths set']);
    QuestionGroup::factory()->create(['name' => 'No subject set']);

    $this->actingAs($this->admin)
        ->get(route('admin.question-groups.index', ['subject_id' => $maths->id]))
        ->assertOk()
        ->assertSee('Maths set')
        ->assertDontSee('No subject set');
});
