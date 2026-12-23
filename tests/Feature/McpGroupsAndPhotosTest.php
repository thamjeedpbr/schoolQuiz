<?php

declare(strict_types=1);

use App\Models\Grade;
use App\Models\Mcp\McpConnection;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Models\User;
use App\Services\Mcp\McpTokens;
use App\Services\Mcp\RemoteImage;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
| AI connectors: dates on every record, question groups, and pictures - by
| link, by ChatGPT attachment, and by the signed upload page.
*/

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    Storage::fake(config('media-library.disk_name'));

    // DNS answers for the fake hosts, so no test touches the network.
    app()->instance(RemoteImage::class, new RemoteImage(fn (string $host): array => match ($host) {
        'internal.example' => ['10.0.0.5'],
        default => ['93.184.216.34'],
    }));

    $this->admin = User::factory()->admin()->create(['name' => 'Asha Admin']);
    $this->token = groupsToken($this->admin);
    $this->maths = Subject::query()->where('code', 'MATHS')->value('id');
});

function groupsToken(User $user): string
{
    [$token, $hash] = McpTokens::make(McpTokens::ACCESS_PREFIX);

    McpConnection::query()->create([
        'user_id' => $user->id, 'name' => 'Test', 'type' => 'token', 'access' => 'write',
        'token_prefix' => McpTokens::displayPrefix($token), 'access_token_hash' => $hash,
        'access_expires_at' => now()->addDay(),
    ]);

    return $token;
}

/** @return array{0: array<string, mixed>, 1: bool} */
function callTool(string $token, string $tool, array $args = []): array
{
    $result = test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args],
    ], ['Authorization' => "Bearer {$token}"])->assertOk()->json('result');

    return [json_decode($result['content'][0]['text'], true), (bool) $result['isError']];
}

function fakeJpeg(): string
{
    return UploadedFile::fake()->image('p.jpg', 40, 40)->getContent();
}

it('gives every question its created and updated dates, and filters the bank by them', function () {
    $this->travelTo(now()->setDate(2026, 12, 1)->setTime(10, 0));
    $old = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['created_by' => $this->admin->id]);

    $this->travelTo(now()->setDate(2026, 12, 20)->setTime(23, 30));
    $new = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    [$full] = callTool($this->token, 'get_question', ['id' => $old->id]);
    expect($full['created_at'])->toBe('2026-12-01T10:00:00+05:30')
        ->and($full['updated_at'])->toBe('2026-12-01T10:00:00+05:30')
        ->and($full['created_by'])->toBe('Asha Admin');

    [$found] = callTool($this->token, 'search_questions', ['created_from' => '2026-12-20', 'created_to' => '2026-12-20']);
    expect(array_column($found['questions'], 'id'))->toBe([$new->id])
        ->and($found['questions'][0]['created_at'])->toBe('2026-12-20T23:30:00+05:30');

    [$bad, $isError] = callTool($this->token, 'search_questions', ['created_from' => '2026-02-31']);
    expect($isError)->toBeTrue()->and($bad['error'])->toContain('not a real date');

    [$lookups] = callTool($this->token, 'list_lookups', ['sections' => ['subjects']]);
    expect($lookups['subjects'][0])->toHaveKeys(['created_at', 'updated_at']);
});

it('creates a read-and-answer group with photos from links, edits it, and removes a photo', function () {
    // A fresh response per request: a faked body stream is read only once.
    Http::fake(['images.example/*' => fn () => Http::response(fakeJpeg(), 200, ['Content-Type' => 'image/jpeg'])]);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['medium' => 'en']);

    [$group, $isError] = callTool($this->token, 'create_question_group', [
        'type' => 'read_and_answer', 'medium' => 'en', 'name' => 'The lighthouse',
        'reference_text' => 'A lighthouse stands on the rocks…', 'subject_id' => $this->maths,
        'question_ids' => [$question->id],
        'photo_urls' => ['https://images.example/a.jpg', 'https://images.example/b.jpg'],
    ]);

    expect($isError)->toBeFalse()
        ->and($group['is_active'])->toBeFalse()
        ->and($group['photos'])->toHaveCount(2)
        ->and($group['questions'][0]['id'])->toBe($question->id)
        ->and($group['created_by'])->toBe('Asha Admin')
        ->and($group['created_at'])->not->toBeNull();

    [$edited] = callTool($this->token, 'update_question_group', ['id' => $group['id'], 'name' => 'The old lighthouse']);
    expect($edited['name'])->toBe('The old lighthouse')
        ->and($edited['reference_text'])->toBe('A lighthouse stands on the rocks…')
        ->and($edited['photos'])->toHaveCount(2);

    [$removed] = callTool($this->token, 'remove_question_group_photo', ['group_id' => $group['id'], 'photo_id' => $group['photos'][0]['id']]);
    expect($removed['photos_left'])->toBe(1);

    [, $isError] = callTool($this->token, 'remove_questions_from_group', ['group_id' => $group['id'], 'ids' => [$question->id]]);
    expect($isError)->toBeFalse()->and(QuestionGroup::query()->find($group['id'])->questions()->count())->toBe(0);
});

it('refuses photos on a plain quiz group, with the panel\'s own message', function () {
    Http::fake(['images.example/*' => Http::response(fakeJpeg(), 200)]);

    [$result, $isError] = callTool($this->token, 'create_question_group', [
        'type' => 'quiz', 'medium' => 'en', 'name' => 'Tables', 'photo_urls' => ['https://images.example/a.jpg'],
    ]);

    expect($isError)->toBeTrue()->and($result['errors'])->toHaveKey('photos')
        ->and(QuestionGroup::query()->count())->toBe(0);
});

it('never fetches a private, internal or plain-http address', function () {
    Http::fake();
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    foreach (['https://internal.example/x.jpg', 'https://127.0.0.1/x.jpg', 'https://169.254.169.254/latest', 'http://images.example/x.jpg'] as $url) {
        [$result, $isError] = callTool($this->token, 'set_question_image', ['id' => $question->id, 'image_url' => $url]);
        expect($isError)->toBeTrue();
    }

    Http::assertNothingSent();
    expect($question->fresh()->imageUrl())->toBeNull();
});

it('takes a picture ChatGPT attached, and advertises the file parameters', function () {
    Http::fake(['files.oaiusercontent.example/*' => Http::response(fakeJpeg(), 200)]);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    [$result, $isError] = callTool($this->token, 'set_question_image', ['id' => $question->id, 'image' => [
        'download_url' => 'https://files.oaiusercontent.example/abc', 'file_id' => 'file_1', 'file_name' => 'tiger.jpg',
    ]]);

    expect($isError)->toBeFalse()->and($result['image_url'])->not->toBeNull();

    $tools = collect($this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['Authorization' => "Bearer {$this->token}"])
        ->json('result.tools'))->keyBy('name');

    expect($tools['set_question_image']['_meta']['openai/fileParams'])->toBe(['image'])
        ->and($tools['create_question_group']['_meta']['openai/fileParams'])->toBe(['photos', 'icon']);
});

it('hands out a signed upload link that puts a photo on exactly that group', function () {
    $group = QuestionGroup::factory()->readAndAnswer()->create();

    [$link] = callTool($this->token, 'get_upload_link', ['target' => 'group_photos', 'id' => $group->id]);
    expect($link['upload_url'])->toContain('signature=');

    $this->get($link['upload_url'])->assertOk()->assertSee($group->name);

    $this->post($link['upload_url'], ['files' => [UploadedFile::fake()->image('one.jpg'), UploadedFile::fake()->image('two.png')]])
        ->assertOk()
        ->assertSee('Uploaded');

    expect($group->fresh()->getMedia(QuestionGroup::PHOTOS))->toHaveCount(2);

    // Claude Code: a plain POST gets JSON.
    $this->post($link['upload_url'], ['files' => [UploadedFile::fake()->image('three.jpg')]], ['Accept' => 'application/json'])
        ->assertOk()->assertJsonPath('uploaded', 1);

    // A tampered link (another group) or an expired one is refused.
    $other = QuestionGroup::factory()->readAndAnswer()->create();
    $this->post(str_replace("/{$group->id}?", "/{$other->id}?", $link['upload_url']), ['files' => [UploadedFile::fake()->image('x.jpg')]])
        ->assertForbidden();

    $this->travel(31)->minutes();
    $this->get($link['upload_url'])->assertForbidden();
    expect($other->fresh()->getMedia(QuestionGroup::PHOTOS))->toHaveCount(0);
});

it('stops an upload link working once its user leaves the panel', function () {
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
    [$link] = callTool($this->token, 'get_upload_link', ['target' => 'question_image', 'id' => $question->id]);

    $this->admin->syncRoles([]);

    $this->post($link['upload_url'], ['files' => [UploadedFile::fake()->image('x.jpg')]])->assertForbidden();
    expect($question->fresh()->imageUrl())->toBeNull();
});

/*
| A group and its own questions in one call.
*/

/** One multiple-choice question, right answer first. */
function mcq(string $body): array
{
    return ['body' => $body, 'type' => 'mcq', 'difficulty' => 'easy', 'options' => [
        ['body' => 'Right', 'is_correct' => true],
        ['body' => 'Wrong', 'is_correct' => false],
    ]];
}

it('creates a group and writes its own questions into it in one call, group-only by default', function () {
    $grade = Grade::query()->where('number', 4)->value('id');

    [$result, $isError] = callTool($this->token, 'create_question_group', [
        'type' => 'quiz', 'medium' => 'en', 'name' => 'Animals',
        'grade_id' => $grade, 'subject_id' => $this->maths,
        'questions' => [mcq('Which animal barks?'), [...mcq('Which animal moos?'), 'is_general' => true]],
    ]);

    expect($isError)->toBeFalse()
        ->and($result['new_questions'])->toHaveCount(2);

    $group = QuestionGroup::query()->findOrFail($result['id']);
    $questions = $group->questions()->orderBy('question_group_question.order')->get();

    // The group's medium, class and subject; drafts; in the order sent.
    expect($questions->pluck('body')->all())->toBe(['Which animal barks?', 'Which animal moos?'])
        ->and($questions->pluck('medium.value')->unique()->all())->toBe(['en'])
        ->and($questions->pluck('grade_id')->unique()->all())->toBe([$grade])
        ->and($questions->pluck('subject_id')->unique()->all())->toBe([$this->maths])
        ->and($questions->pluck('is_general')->all())->toBe([false, true])
        ->and($questions->every(fn (Question $q) => $q->verified_at === null))->toBeTrue();
});

it('saves nothing - not even the group - when one new question is wrong', function () {
    [$result, $isError] = callTool($this->token, 'create_question_group', [
        'type' => 'quiz', 'medium' => 'en', 'name' => 'Half made', 'subject_id' => $this->maths,
        'questions' => [mcq('Fine one'), ['body' => 'No options', 'type' => 'mcq', 'difficulty' => 'easy']],
    ]);

    expect($isError)->toBeTrue()
        ->and(json_encode($result))->toContain('"index":1')
        ->and(QuestionGroup::query()->count())->toBe(0)
        ->and(Question::query()->count())->toBe(0);
});

it('refuses a new question in another medium than its group', function () {
    [, $isError] = callTool($this->token, 'create_question_group', [
        'type' => 'quiz', 'medium' => 'en', 'name' => 'English set', 'subject_id' => $this->maths,
        'questions' => [[...mcq('ഒരു ചോദ്യം'), 'medium' => 'ml']],
    ]);

    expect($isError)->toBeTrue()->and(QuestionGroup::query()->count())->toBe(0);
});

it('writes new questions into an existing group after the ones already there', function () {
    $group = QuestionGroup::factory()->create(['medium' => 'ml', 'subject_id' => $this->maths]);
    $existing = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
    $group->questions()->sync([$existing->id => ['order' => 1]]);

    [$result, $isError] = callTool($this->token, 'add_questions_to_group', [
        'group_id' => $group->id,
        'new_questions' => [mcq('പുതിയ ചോദ്യം')],
    ]);

    expect($isError)->toBeFalse()
        ->and($result['questions_in_group'])->toBe(2);

    $added = Question::query()->findOrFail($result['new_questions'][0]['id']);
    expect($group->questions()->orderBy('question_group_question.order')->pluck('questions.id')->all())->toBe([$existing->id, $added->id])
        ->and($added->is_general)->toBeFalse()
        ->and($added->medium->value)->toBe('ml');
});

it('asks for something to add', function () {
    $group = QuestionGroup::factory()->create();

    [$result, $isError] = callTool($this->token, 'add_questions_to_group', ['group_id' => $group->id]);

    expect($isError)->toBeTrue()->and($result['error'])->toContain('new_questions');
});

it('replaces a question\'s picture on update, deletes the old file, and keeps it otherwise', function () {
    Http::fake(['*' => fn () => Http::response(fakeJpeg(), 200)]);
    $question = Question::factory()->withOptions()->create(['type' => 'image_identify']);
    $disk = Storage::disk(config('media-library.disk_name'));

    callTool($this->token, 'set_question_image', ['id' => $question->id, 'image_url' => 'https://images.example/old.jpg']);
    $old = $question->fresh()->getFirstMedia(Question::IMAGE);
    $disk->assertExists($old->getPathRelativeToRoot());

    // By link, together with another field.
    [$result, $isError] = callTool($this->token, 'update_question', ['id' => $question->id, 'body' => 'Which animal?', 'image_url' => 'https://images.example/new.jpg']);
    $new = $question->fresh()->getMedia(Question::IMAGE);
    expect($isError)->toBeFalse()
        ->and($new)->toHaveCount(1)
        ->and($new[0]->file_name)->toBe('new.jpg')
        ->and($result['body'])->toBe('Which animal?')
        ->and($result['image_url'])->toBe($question->fresh()->imageUrl())
        ->and($result['options'])->toHaveCount(4);
    $disk->assertMissing($old->getPathRelativeToRoot());
    $disk->assertExists($new[0]->getPathRelativeToRoot());

    // By ChatGPT attachment, on its own.
    [, $isError] = callTool($this->token, 'update_question', ['id' => $question->id, 'image' => [
        'download_url' => 'https://files.example/x', 'file_id' => 'f1', 'file_name' => 'chat.jpg',
    ]]);
    expect($isError)->toBeFalse()
        ->and($question->fresh()->getMedia(Question::IMAGE)->pluck('file_name')->all())->toBe(['chat.jpg']);

    // An edit that says nothing about the picture leaves it alone.
    callTool($this->token, 'update_question', ['id' => $question->id, 'difficulty' => 'hard']);
    expect($question->fresh()->getFirstMedia(Question::IMAGE)?->file_name)->toBe('chat.jpg');

    callTool($this->token, 'update_question', ['id' => $question->id, 'remove_image' => true]);
    expect($question->fresh()->imageUrl())->toBeNull();
});

it('changes nothing when the new picture is refused', function () {
    Http::fake(['images.example/ok.jpg' => fn () => Http::response(fakeJpeg(), 200), '*' => fn () => Http::response('not a picture', 200)]);
    $question = Question::factory()->withOptions()->create(['body' => 'Before']);
    callTool($this->token, 'set_question_image', ['id' => $question->id, 'image_url' => 'https://images.example/ok.jpg']);

    [$result, $isError] = callTool($this->token, 'update_question', ['id' => $question->id, 'body' => 'After', 'image_url' => 'https://images.example/bad.jpg']);

    expect($isError)->toBeTrue()->and($result['errors'])->toHaveKey('image')
        ->and($question->fresh()->body)->toBe('Before')
        ->and($question->fresh()->getFirstMedia(Question::IMAGE)?->file_name)->toBe('ok.jpg');
});

it('says so when a picture is sent where it cannot go, instead of dropping it', function () {
    $question = Question::factory()->withOptions()->create();
    $options = [['body' => 'A', 'is_correct' => true, 'image_url' => 'https://images.example/a.jpg'], ['body' => 'B', 'is_correct' => false]];

    expect(callTool($this->token, 'update_question', ['id' => $question->id, 'options' => $options])[0]['error'])->toContain('text only')
        ->and(callTool($this->token, 'update_question', ['id' => $question->id, 'new_photo' => 'x'])[0]['error'])->toContain('new_photo')
        ->and($question->fresh()->options)->toHaveCount(4);

    [$result] = callTool($this->token, 'create_questions', ['questions' => [['body' => 'x', 'image' => ['download_url' => 'https://images.example/a.jpg', 'file_id' => 'f']]]]);
    expect($result['created'])->toBe([])->and($result['failed'][0]['message'])->toContain('set_question_image');
});

/** @return array<string, mixed> */
function pictureQuestion(int $subject, string $url): array
{
    return [
        'body' => 'Which animal is this?', 'type' => 'image_identify', 'difficulty' => 'easy', 'medium' => 'en', 'subject_id' => $subject,
        'options' => [['body' => 'Cat', 'is_correct' => true], ['body' => 'Dog', 'is_correct' => false]],
        'image_url' => $url,
    ];
}

it('creates questions together with their pictures, and costs only the one whose picture is refused', function () {
    Http::fake(['images.example/bad.jpg' => fn () => Http::response('not a picture', 200), '*' => fn () => Http::response(fakeJpeg(), 200)]);

    [$result] = callTool($this->token, 'create_questions', ['questions' => [
        pictureQuestion($this->maths, 'https://images.example/cat.jpg'),
        pictureQuestion($this->maths, 'https://images.example/bad.jpg'),
        pictureQuestion($this->maths, 'https://internal.example/x.jpg'),
    ]]);

    expect($result['created'])->toHaveCount(1)
        ->and(array_column($result['failed'], 'index'))->toBe([1, 2])
        ->and(Question::query()->count())->toBe(1)
        ->and(Question::query()->firstOrFail()->getFirstMedia(Question::IMAGE)?->file_name)->toBe('cat.jpg');
});

it('writes picture questions into a group, and saves nothing when one picture is refused', function () {
    Http::fake(['images.example/bad.jpg' => fn () => Http::response('not a picture', 200), '*' => fn () => Http::response(fakeJpeg(), 200)]);
    $group = ['type' => 'quiz', 'medium' => 'en', 'name' => 'Animals'];

    [, $isError] = callTool($this->token, 'create_question_group', [...$group, 'questions' => [
        pictureQuestion($this->maths, 'https://images.example/cat.jpg'), pictureQuestion($this->maths, 'https://images.example/bad.jpg'),
    ]]);
    expect($isError)->toBeTrue()->and(QuestionGroup::query()->count())->toBe(0)->and(Question::query()->count())->toBe(0);

    [$made, $isError] = callTool($this->token, 'create_question_group', [...$group, 'questions' => [pictureQuestion($this->maths, 'https://images.example/cat.jpg')]]);
    expect($isError)->toBeFalse()
        ->and(Question::query()->findOrFail($made['new_questions'][0]['id'])->imageUrl())->not->toBeNull();
});

it('replaces group photos and the icon, even on a full group, and keeps the old when the new is refused', function () {
    Http::fake([
        'images.example/bad.jpg' => fn () => Http::response('not a picture', 200),
        'images.example/*.png' => fn () => Http::response(UploadedFile::fake()->image('i.png', 40, 40)->getContent(), 200),
        '*' => fn () => Http::response(fakeJpeg(), 200),
    ]);
    [$group] = callTool($this->token, 'create_question_group', [
        'type' => 'read_and_answer', 'medium' => 'en', 'name' => 'Full', 'reference_text' => 'Text',
        'photo_urls' => array_map(fn (int $i): string => "https://images.example/{$i}.jpg", range(1, QuestionGroup::MAX_PHOTOS)),
        'icon_url' => 'https://images.example/old.png',
    ]);
    $model = QuestionGroup::query()->findOrFail($group['id']);
    $old = $model->getMedia(QuestionGroup::PHOTOS)->first();
    $oldIcon = $model->getFirstMedia(QuestionGroup::ICON);
    $disk = Storage::disk(config('media-library.disk_name'));
    $update = fn (array $args): array => callTool($this->token, 'update_question_group', ['id' => $group['id'], ...$args]);

    // No room without taking one off; a refused picture or a wrong id changes nothing.
    expect($update(['photo_urls' => ['https://images.example/new.jpg']])[0]['errors'])->toHaveKey('photos')
        ->and($update(['photo_urls' => ['https://images.example/bad.jpg'], 'remove_photo_ids' => [$old->id]])[1])->toBeTrue()
        ->and($update(['remove_photo_ids' => [$old->id, 999999]])[0]['error'])->toContain('999999')
        ->and($update(['photo' => 'x'])[0]['error'])->toContain('photo')
        ->and($model->fresh()->getMedia(QuestionGroup::PHOTOS))->toHaveCount(QuestionGroup::MAX_PHOTOS);
    $disk->assertExists($old->getPathRelativeToRoot());

    [$edited, $isError] = $update(['photo_urls' => ['https://images.example/new.jpg'], 'remove_photo_ids' => [$old->id], 'icon_url' => 'https://images.example/new.png']);
    expect($isError)->toBeFalse()
        ->and($edited['photos'])->toHaveCount(QuestionGroup::MAX_PHOTOS)
        ->and(array_column($edited['photos'], 'id'))->not->toContain($old->id)
        ->and($edited['photos'][QuestionGroup::MAX_PHOTOS - 1]['url'])->toContain('new')
        ->and($model->fresh()->getMedia(QuestionGroup::ICON)->pluck('file_name')->all())->toBe(['new.png']);
    $disk->assertMissing($old->getPathRelativeToRoot());
    $disk->assertMissing($oldIcon->getPathRelativeToRoot());

    expect($update(['remove_icon' => true])[0]['icon_url'])->toBeNull();
});
