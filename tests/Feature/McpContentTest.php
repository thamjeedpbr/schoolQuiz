<?php

declare(strict_types=1);

use App\Models\Badge;
use App\Models\Banner;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Mcp\McpConnection;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Reward;
use App\Models\Subject;
use App\Models\Topic;
use App\Models\User;
use App\Services\Mcp\McpTokens;
use App\Services\Mcp\RemoteImage;
use App\Support\AdminCategory;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
| AI connectors: classes, subjects, topics, exam categories, banners, levels,
| badges and rewards - the panel's simple forms, saved through the panel's save.
*/

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    Storage::fake(config('media-library.disk_name'));
    app()->instance(RemoteImage::class, new RemoteImage(fn (): array => ['93.184.216.34']));

    $this->admin = User::factory()->admin()->create();
    $this->editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
    $this->lss = ExamCategory::defaultId();
    $this->uss = ExamCategory::query()->where('code', 'USS')->value('id');
});

/** @return array{0: array<string, mixed>, 1: bool} */
function contentTool(User $user, string $tool, array $args = [], string $access = 'write'): array
{
    [$token, $hash] = McpTokens::make(McpTokens::ACCESS_PREFIX);

    McpConnection::query()->create([
        'user_id' => $user->id, 'name' => 'Test', 'type' => 'token', 'access' => $access,
        'token_prefix' => McpTokens::displayPrefix($token), 'access_token_hash' => $hash,
        'access_expires_at' => now()->addDay(),
    ]);

    $result = test()->postJson('/mcp', [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $args],
    ], ['Authorization' => "Bearer {$token}"])->assertOk()->json('result');

    return [json_decode($result['content'][0]['text'], true), (bool) $result['isError']];
}

it('adds a subject to the category it is told, never the panel session\'s, and edits only what is sent', function () {
    AdminCategory::set($this->lss);

    [$made, $error] = contentTool($this->editor, 'save_subject', [
        'exam_category_id' => $this->uss, 'code' => 'ROBOTICS', 'name_ml' => 'റോബോട്ടിക്സ്', 'name_en' => 'Robotics',
    ]);

    expect($error)->toBeFalse()->and($made['created'])->toBeTrue()
        ->and($made['record']['exam_category_id'])->toBe($this->uss);

    [$edited] = contentTool($this->editor, 'save_subject', ['id' => $made['record']['id'], 'name_en' => 'Robots']);
    $subject = Subject::query()->findOrFail($made['record']['id']);

    expect($edited['created'])->toBeFalse()
        ->and($subject->name)->toEqual(['ml' => 'റോബോട്ടിക്സ്', 'en' => 'Robots'])
        ->and($subject->code)->toBe('ROBOTICS')
        ->and($subject->is_active)->toBeTrue()
        ->and(AdminCategory::id())->toBe($this->lss);

    // The same code is refused twice in one category, and a record keeps its own.
    expect(contentTool($this->editor, 'save_subject', ['exam_category_id' => $this->uss, 'code' => 'ROBOTICS', 'name_ml' => 'x'])[0]['errors'])->toHaveKey('code')
        ->and(contentTool($this->editor, 'save_subject', ['id' => $subject->id, 'exam_category_id' => $this->lss])[1])->toBeTrue();
});

it('changes a topic and a class, and refuses another category\'s subject', function () {
    $maths = Subject::query()->inExamCategory($this->lss)->where('code', 'MATHS')->firstOrFail();
    $topic = Topic::query()->create(['exam_category_id' => $this->lss, 'subject_id' => $maths->id, 'name' => ['ml' => 'ഭിന്നം'], 'is_active' => true]);
    $foreign = Subject::query()->create(['exam_category_id' => $this->uss, 'code' => 'ZZ', 'name' => ['ml' => 'z']]);

    [$result, $error] = contentTool($this->editor, 'update_topic', ['id' => $topic->id, 'name_en' => 'Fractions', 'is_active' => false]);
    expect($error)->toBeFalse()
        ->and($topic->fresh()->name)->toEqual(['ml' => 'ഭിന്നം', 'en' => 'Fractions'])
        ->and($topic->fresh()->is_active)->toBeFalse()
        ->and($result['record']['subject_id'])->toBe($maths->id);

    expect(contentTool($this->editor, 'update_topic', ['id' => $topic->id, 'subject_id' => $foreign->id])[0]['errors'])->toHaveKey('subject_id')
        ->and(contentTool($this->editor, 'update_topic', ['name_en' => 'New'])[1])->toBeTrue();

    $class = Grade::query()->where('number', 4)->firstOrFail();
    contentTool($this->editor, 'save_class', ['id' => $class->id, 'name_en' => 'Standard Four']);
    expect($class->fresh()->name['en'])->toBe('Standard Four')->and($class->fresh()->number)->toBe(4);
});

it('starts a new exam category switched off, last and unpublished', function () {
    [$made, $error] = contentTool($this->admin, 'save_exam_category', ['code' => 'NEWEXAM', 'name_ml' => 'പുതിയത്', 'uses_grades' => false]);
    $category = ExamCategory::query()->findOrFail($made['record']['id']);

    expect($error)->toBeFalse()
        ->and($category->is_active)->toBeFalse()
        ->and($category->is_published)->toBeFalse()
        ->and($category->order)->toBe(ExamCategory::query()->max('order'))
        ->and(ExamCategory::defaultId())->toBe($this->lss);
});

it('moves students when a category\'s classes change, as the panel does, and keeps the classes otherwise', function () {
    $class = Grade::query()->where('number', 4)->firstOrFail();
    $lss = ExamCategory::query()->findOrFail($this->lss);
    $uss = ExamCategory::query()->findOrFail($this->uss);
    $lss->grades()->sync([$class->id]);
    $uss->grades()->sync([$class->id]);
    $student = makeStudent(4);
    expect($student->fresh()->exam_category_id)->toBe($this->lss);

    contentTool($this->admin, 'save_exam_category', ['id' => $this->lss, 'short_name' => 'LSS!']);
    expect($lss->grades()->pluck('grades.id')->all())->toBe([$class->id])
        ->and($student->fresh()->exam_category_id)->toBe($this->lss);

    [$result] = contentTool($this->admin, 'save_exam_category', ['id' => $this->lss, 'grades' => []]);
    expect($result['students_moved_to_another_exam_category'])->toBe(1)
        ->and($student->fresh()->exam_category_id)->toBe($this->uss);
});

it('makes a banner switched off, with a picture from a link and India-time dates, then edits it', function () {
    Http::fake(['https://pics.example/*' => Http::response(UploadedFile::fake()->image('b.png', 40, 40)->getContent(), 200, ['Content-Type' => 'image/png'])]);

    [$made, $error] = contentTool($this->admin, 'save_banner', [
        'title_en' => 'Happy Onam!', 'title_ml' => 'ഓണാശംസകൾ!', 'layout' => 'image', 'link_url' => '/app/play',
        'starts_at' => '2027-01-01T00:00:00Z', 'ends_at' => '2027-01-02 18:00', 'image_url' => 'https://pics.example/b.png',
    ]);
    $banner = Banner::query()->findOrFail($made['record']['id']);

    expect($error)->toBeFalse()
        ->and($banner->is_active)->toBeFalse()
        ->and($banner->isFullImage())->toBeTrue()
        ->and($banner->starts_at->format('Y-m-d H:i'))->toBe('2027-01-01 05:30')
        ->and($banner->ends_at->format('Y-m-d H:i'))->toBe('2027-01-02 18:00');

    contentTool($this->admin, 'save_banner', ['id' => $banner->id, 'is_active' => true, 'subtitle_en' => 'Play today']);
    $banner = $banner->fresh();
    expect($banner->is_active)->toBeTrue()
        ->and($banner->title['en'])->toBe('Happy Onam!')
        ->and($banner->starts_at->format('Y-m-d H:i'))->toBe('2027-01-01 05:30')
        ->and($banner->imageUrl())->not->toBeNull();

    [$list] = contentTool($this->admin, 'list_banners', ['exam_category_id' => $this->lss], 'read');
    expect(collect($list['banners'])->pluck('id'))->toContain($banner->id);

    contentTool($this->admin, 'save_banner', ['id' => $banner->id, 'remove_image' => true]);
    expect($banner->fresh()->imageUrl())->toBeNull();
});

it('points a banner at a screen by name, and keeps it when something else is edited', function () {
    [$made] = contentTool($this->admin, 'save_banner', ['title_en' => 'Ranks', 'link_to' => 'leaderboards']);
    $banner = Banner::query()->findOrFail($made['record']['id']);

    expect($banner->link_url)->toBe('/app/leaderboards')
        ->and($made['record']['link_to'])->toBe('leaderboards');

    contentTool($this->admin, 'save_banner', ['id' => $banner->id, 'subtitle_en' => 'See yours']);
    expect($banner->fresh()->link_url)->toBe('/app/leaderboards');

    contentTool($this->admin, 'save_banner', ['id' => $banner->id, 'link_to' => null]);
    expect($banner->fresh()->link_url)->toBeNull();
});

it('keeps an animated picture moving, and sets the tap animation', function () {
    // Two frames, larger than the size below which nothing is compressed.
    $frames = new Imagick;
    foreach (['orange', 'green'] as $colour) {
        $frame = new Imagick;
        $frame->newImage(600, 300, $colour, 'webp');
        $frame->addNoiseImage(Imagick::NOISE_GAUSSIAN);
        $frame->setImageDelay(20);
        $frames->addImage($frame);
    }
    $animated = $frames->getImagesBlob();
    expect($animated)->toContain('ANIM')->and(strlen($animated))->toBeGreaterThan((int) config('quiz.uploads.skip_below_kb') * 1024);
    Http::fake(['pics.test/*' => Http::response($animated)]);

    [$made] = contentTool($this->admin, 'save_banner', [
        'title_en' => 'Republic Day', 'layout' => 'image', 'image_url' => 'https://pics.test/flag.webp',
        'link_to' => 'daily_quiz', 'tap_animation' => 'republic_day',
    ]);
    $banner = Banner::query()->findOrFail($made['record']['id']);

    expect($made['record']['tap_animation'])->toBe('republic_day')
        ->and(stream_get_contents($banner->getFirstMedia(Banner::IMAGE)->stream()))->toBe($animated);
})->skip(! extension_loaded('imagick'), 'Needs Imagick to make an animated picture.');

it('refuses a full-image banner without a picture, and a field that does not exist', function () {
    $before = Banner::query()->count();

    expect(contentTool($this->admin, 'save_banner', ['title_en' => 'Empty', 'layout' => 'image'])[0]['errors'])->toHaveKey('image')
        ->and(contentTool($this->admin, 'save_banner', ['title_en' => 'Pink', 'colour' => 'pink'])[0]['error'])->toContain('colour')
        ->and(Banner::query()->count())->toBe($before);
});

it('takes a banner picture and a subject icon through the upload link', function () {
    $banner = Banner::query()->create(['exam_category_id' => $this->uss, 'title' => ['en' => 'Card'], 'order' => 0]);
    $subject = Subject::query()->create(['exam_category_id' => $this->uss, 'code' => 'ART2', 'name' => ['ml' => 'കല']]);

    foreach (['banner_image' => $banner, 'subject_icon' => $subject] as $target => $record) {
        [$link] = contentTool($this->admin, 'get_upload_link', ['target' => $target, 'id' => $record->id]);
        $this->get($link['upload_url'])->assertOk();
        $this->post($link['upload_url'], ['files' => [UploadedFile::fake()->image('p.png', 40, 40)]], ['Accept' => 'application/json'])->assertOk();
    }

    expect($banner->fresh()->imageUrl())->not->toBeNull()
        ->and($banner->fresh()->title)->toBe(['en' => 'Card'])
        ->and($subject->fresh()->iconUrl())->not->toBeNull()
        ->and(contentTool($this->editor, 'get_upload_link', ['target' => 'banner_image', 'id' => $banner->id])[1])->toBeTrue();
});

it('reads and changes levels, badges and rewards', function () {
    [$all, $error] = contentTool($this->editor, 'get_gamification', [], 'read');
    expect($error)->toBeFalse()
        ->and($all['levels'])->not->toBeEmpty()
        ->and($all['badges'][0])->toHaveKeys(['criteria_type', 'criteria_value', 'earned_by_students'])
        ->and($all['rewards'][0])->toHaveKey('coins');

    // A level keeps its place on its own category's ladder.
    $top = Level::query()->inExamCategory($this->lss)->orderByDesc('level_number')->firstOrFail();
    $next = ['exam_category_id' => $this->lss, 'level_number' => $top->level_number + 1, 'title_ml' => 'മഹാരഥൻ'];
    expect(contentTool($this->admin, 'save_level', [...$next, 'xp_required' => $top->xp_required])[0]['errors'])->toHaveKey('xp_required');

    [$level] = contentTool($this->admin, 'save_level', [...$next, 'xp_required' => $top->xp_required + 500]);
    contentTool($this->admin, 'save_level', ['id' => $level['record']['id'], 'title_en' => 'Legend']);
    expect(Level::query()->findOrFail($level['record']['id']))
        ->xp_required->toBe($top->xp_required + 500)
        ->title->toEqual(['ml' => 'മഹാരഥൻ', 'en' => 'Legend']);

    [$badge] = contentTool($this->admin, 'save_badge', [
        'code' => 'MATHS_ACE', 'name_ml' => 'കണക്ക് താരം', 'icon' => '🏅',
        'criteria_type' => 'subject_mastery', 'criteria_value' => 80, 'criteria_subject_code' => 'MATHS', 'criteria_after_level' => 3,
    ]);
    contentTool($this->admin, 'save_badge', ['id' => $badge['record']['id'], 'criteria_value' => 90]);
    $saved = Badge::query()->findOrFail($badge['record']['id']);
    expect($saved->criteria)->toEqual(['type' => 'subject_mastery', 'value' => 90, 'subject_code' => 'MATHS', 'after_level' => 3])
        ->and($saved->is_active)->toBeFalse()
        ->and($saved->icon)->toBe('🏅');

    $reward = Reward::query()->where('day_index', 1)->firstOrFail();
    contentTool($this->admin, 'save_reward', ['id' => $reward->id, 'coins' => 77]);
    expect($reward->fresh())->payload->coins->toBe(77)->day_index->toBe(1)->is_active->toBe($reward->is_active);
});

it('keeps what reaches every student for administrators, and writes off a read-only connection', function () {
    foreach (['save_exam_category', 'save_banner', 'save_level', 'save_badge', 'save_reward'] as $tool) {
        [$result, $error] = contentTool($this->editor, $tool, ['is_active' => true]);
        expect($error)->toBeTrue()->and($result['error'])->toContain('role');
    }

    [$result, $error] = contentTool($this->admin, 'save_reward', ['type' => 'milestone', 'coins' => 5], 'read');
    expect($error)->toBeTrue()->and($result['error'])->toContain('read-only');
});

it('sets what levels after the last one cost, for administrators, by the panel\'s rule', function () {
    [$set, $error] = contentTool($this->admin, 'set_xp_after_last_level', ['xp' => 3000]);

    expect($error)->toBeFalse()->and($set['xp_after_last_level'])->toBe(3000)
        ->and(AppSettings::levelEndlessStep())->toBe(3000)
        ->and(contentTool($this->admin, 'get_gamification')[0]['xp_after_last_level'])->toBe(3000)
        ->and(contentTool($this->admin, 'set_xp_after_last_level', ['xp' => 5])[0]['errors'])->toHaveKey('xp')
        ->and(contentTool($this->editor, 'set_xp_after_last_level', ['xp' => 4000])[1])->toBeTrue()
        ->and(AppSettings::levelEndlessStep())->toBe(3000);
});

it('marks and finds the questions that count as new', function () {
    $new = Question::factory()->withOptions()->create();
    $old = Question::factory()->withOptions()->create();
    $draft = Question::factory()->draft()->withOptions()->create();
    $new->forceFill(['first_live_at' => now()->subDay()])->save();
    $old->forceFill(['first_live_at' => now()->subDays(60)])->save();

    $ids = fn (bool $isNew): array => collect(contentTool($this->admin, 'search_questions', ['is_new' => $isNew])[0]['questions'])->pluck('id')->all();
    expect($ids(true))->toBe([$new->id])
        ->and($ids(false))->toEqualCanonicalizing([$old->id, $draft->id]);

    [$full] = contentTool($this->admin, 'get_question', ['id' => $new->id]);
    expect($full['is_new'])->toBeTrue()->and($full['new_until'])->not->toBeNull()
        ->and(contentTool($this->admin, 'get_question', ['id' => $old->id])[0]['is_new'])->toBeFalse();
});

it('counts the bank by exam category, an untagged question being the default one\'s', function () {
    Question::factory()->withOptions()->create(['exam_category_id' => $this->lss]);
    Question::factory()->withOptions()->create()->forceFill(['exam_category_id' => null])->saveQuietly();
    Question::factory()->draft()->withOptions()->create(['exam_category_id' => $this->uss]);

    [$all] = contentTool($this->admin, 'question_bank_stats');
    $by = collect($all['by_exam_category'])->keyBy('exam_category_id');
    expect($by[$this->lss])->questions->toBe(2)->servable_to_students->toBe(2)
        ->and($by[$this->uss])->questions->toBe(1)->servable_to_students->toBe(0);

    expect(contentTool($this->admin, 'question_bank_stats', ['exam_category_id' => $this->uss])[0]['total'])->toBe(1)
        ->and(contentTool($this->admin, 'search_questions', ['exam_category_id' => $this->lss])[0]['total'])->toBe(2);
});

it('reorders a group from its complete list, and refuses a partial one', function () {
    $group = QuestionGroup::query()->create(['type' => 'quiz', 'medium' => 'ml', 'name' => 'Set', 'order' => 0]);
    $ids = Question::factory()->count(3)->withOptions()->create()->pluck('id')->all();
    $group->questions()->attach([$ids[0] => ['order' => 0], $ids[1] => ['order' => 1], $ids[2] => ['order' => 2]]);

    [$done, $error] = contentTool($this->editor, 'reorder_question_group', ['group_id' => $group->id, 'ids' => array_reverse($ids)]);
    expect($error)->toBeFalse()->and($done['order'])->toBe(array_reverse($ids));

    [$refused] = contentTool($this->editor, 'reorder_question_group', ['group_id' => $group->id, 'ids' => [$ids[0], $ids[1]]]);
    expect($refused['missing'])->toBe([$ids[2]])
        ->and($group->questions()->pluck('questions.id')->all())->toBe(array_reverse($ids));
});

it('replaces and removes a subject icon and a banner picture, deleting the old file', function () {
    Http::fake(['*' => fn () => Http::response(UploadedFile::fake()->image('p.png', 40, 40)->getContent(), 200)]);
    $disk = Storage::disk(config('media-library.disk_name'));
    $banner = Banner::query()->create(['exam_category_id' => $this->uss, 'title' => ['en' => 'Card'], 'order' => 0]);
    $subject = Subject::query()->create(['exam_category_id' => $this->uss, 'code' => 'ART3', 'name' => ['ml' => 'കല']]);

    foreach ([['save_banner', 'image', 'image_url', Banner::IMAGE, $banner], ['save_subject', 'icon', 'icon_url', Subject::ICON, $subject]] as [$tool, $argument, $shown, $collection, $record]) {
        contentTool($this->admin, $tool, ['id' => $record->id, "{$argument}_url" => 'https://images.example/old.png']);
        $old = $record->fresh()->getFirstMedia($collection);

        [$result, $error] = contentTool($this->admin, $tool, ['id' => $record->id, "{$argument}_url" => 'https://images.example/new.png']);
        expect($error)->toBeFalse()
            ->and($record->fresh()->getMedia($collection)->pluck('file_name')->all())->toBe(['new.png'])
            ->and($result['record'][$shown])->not->toBeNull();
        $disk->assertMissing($old->getPathRelativeToRoot());

        [$result] = contentTool($this->admin, $tool, ['id' => $record->id, "remove_{$argument}" => true]);
        expect($result['record'][$shown])->toBeNull();
    }
});

it('sets, replaces and removes a badge and a reward image, keeping the emoji and everything else', function () {
    Http::fake(['*/bad.png' => fn () => Http::response('not a picture', 200), '*' => fn () => Http::response(UploadedFile::fake()->image('p.png', 40, 40)->getContent(), 200)]);
    $disk = Storage::disk(config('media-library.disk_name'));
    $badge = Badge::query()->where('icon', '!=', '')->firstOrFail();
    $reward = Reward::query()->where('day_index', 1)->firstOrFail();

    foreach (['save_badge' => $badge, 'save_reward' => $reward] as $tool => $record) {
        $before = $record->fresh()->getAttributes();
        contentTool($this->admin, $tool, ['id' => $record->id, 'image_url' => 'https://images.example/old.png']);
        $old = $record->fresh()->getFirstMedia($record::ICON);

        [$result, $error] = contentTool($this->admin, $tool, ['id' => $record->id, 'image_url' => 'https://images.example/new.png']);
        expect($error)->toBeFalse()
            ->and($record->fresh()->getMedia($record::ICON)->pluck('file_name')->all())->toHaveCount(1)
            ->and($result['record']['image_url'])->toBe($record->fresh()->iconUrl())->not->toBeNull()
            ->and(collect($record->fresh()->getAttributes())->except('updated_at')->all())->toEqual(collect($before)->except('updated_at')->all());
        $disk->assertMissing($old->getPathRelativeToRoot());

        [$result, $error] = contentTool($this->admin, $tool, ['id' => $record->id, 'image_url' => 'https://images.example/bad.png']);
        expect($error)->toBeTrue()->and($result['errors'])->toHaveKey('icon_image')->and($record->fresh()->iconUrl())->not->toBeNull();

        contentTool($this->admin, $tool, ['id' => $record->id, 'remove_image' => true]);
        expect($record->fresh()->iconUrl())->toBeNull();
    }

    // A new one brings its image, and the emoji still changes on its own.
    [$made] = contentTool($this->admin, 'save_badge', ['code' => 'STAR', 'name_ml' => 'താരം', 'criteria_type' => 'level', 'criteria_value' => 5, 'image_url' => 'https://images.example/a.png']);
    expect($made['record']['image_url'])->not->toBeNull();
    expect(contentTool($this->admin, 'save_badge', ['id' => $badge->id, 'icon' => '🚀'])[0]['record']['icon'])->toBe('🚀');

    expect(contentTool($this->admin, 'save_level', ['id' => Level::query()->firstOrFail()->id, 'icon_url' => 'https://images.example/a.png'])[0]['error'])->toContain('no picture');
});

it('takes badge and reward images through the upload link, for administrators only', function () {
    foreach (['badge_image' => Badge::query()->firstOrFail(), 'reward_image' => Reward::query()->firstOrFail()] as $target => $record) {
        [$link] = contentTool($this->admin, 'get_upload_link', ['target' => $target, 'id' => $record->id]);
        $this->get($link['upload_url'])->assertOk();
        $this->post($link['upload_url'], ['files' => [UploadedFile::fake()->image('p.png', 40, 40)]], ['Accept' => 'application/json'])->assertOk();

        expect($record->fresh()->iconUrl())->not->toBeNull()
            ->and(contentTool($this->editor, 'get_upload_link', ['target' => $target, 'id' => $record->id])[1])->toBeTrue();
    }
});
