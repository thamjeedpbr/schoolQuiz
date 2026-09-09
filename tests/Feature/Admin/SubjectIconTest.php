<?php

declare(strict_types=1);

use App\Models\Subject;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * The subject icon: uploaded in the admin panel, sent to the app as a URL, and
 * absent without breaking anything.
 *
 * That last one is the point worth protecting. A subject with no picture is a
 * designed state - the app draws its first letter in a coloured tile - so no
 * test here may make the upload feel required.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->admin = User::factory()->admin()->create();
});

it('uploads an icon from the admin form', function (): void {
    Storage::fake('public');

    $this->actingAs($this->admin)
        ->post('/admin/subjects', [
            'code' => 'MATHS',
            'name' => ['en' => 'Mathematics', 'ml' => 'ഗണിതം'],
            'order' => 0,
            'is_active' => '1',
            'icon_image' => UploadedFile::fake()->image('maths.png'),
        ])
        ->assertRedirect('/admin/subjects');

    expect(Subject::query()->firstOrFail()->iconUrl())->not->toBeNull();
});

it('creates a subject without one, because the app draws a letter instead', function (): void {
    $this->actingAs($this->admin)
        ->post('/admin/subjects', [
            'code' => 'HINDI',
            'name' => ['en' => 'Hindi', 'ml' => 'ഹിന്ദി'],
            'order' => 0,
            'is_active' => '1',
        ])
        ->assertRedirect('/admin/subjects');

    expect(Subject::query()->firstOrFail())
        ->code->toBe('HINDI')
        ->and(Subject::query()->firstOrFail()->iconUrl())->toBeNull();
});

it('replaces the old picture rather than collecting them', function (): void {
    Storage::fake('public');

    $subject = Subject::query()->create([
        'code' => 'EVS', 'name' => ['en' => 'EVS', 'ml' => 'പരിസരപഠനം'], 'order' => 0, 'is_active' => true,
    ]);

    foreach (['first.png', 'second.png'] as $file) {
        $this->actingAs($this->admin)->put("/admin/subjects/{$subject->id}", [
            'code' => 'EVS',
            'name' => ['en' => 'EVS', 'ml' => 'പരിസരപഠനം'],
            'order' => 0,
            'is_active' => '1',
            'icon_image' => UploadedFile::fake()->image($file),
        ]);
    }

    // singleFile(): the second upload means "use this one instead".
    expect($subject->fresh()->getMedia(Subject::ICON))->toHaveCount(1);
});

it('removes the icon without touching the rest of the subject', function (): void {
    Storage::fake('public');

    $subject = Subject::query()->create([
        'code' => 'GK', 'name' => ['en' => 'General Knowledge', 'ml' => 'പൊതുവിജ്ഞാനം'], 'order' => 3, 'is_active' => true,
    ]);
    $subject->addMedia(UploadedFile::fake()->image('gk.png'))->toMediaCollection(Subject::ICON);

    $this->actingAs($this->admin)->delete("/admin/subjects/{$subject->id}/icon");

    expect($subject->fresh())
        ->code->toBe('GK')
        ->order->toBe(3)
        ->and($subject->fresh()->iconUrl())->toBeNull();
});

it('sends the icon to the app as a URL, and null when there is none', function (): void {
    Storage::fake('public');

    // The real catalogue, because this asserts on the shape the app receives.
    $this->seed(Database\Seeders\TaxonomySeeder::class);
    $this->seed(Database\Seeders\ExamCategorySeeder::class);

    $student = makeStudent(4);

    $withIcon = Subject::query()->where('code', 'MATHS')->firstOrFail();
    $withIcon->addMedia(UploadedFile::fake()->image('maths.png'))->toMediaCollection(Subject::ICON);

    $subjects = collect(
        actingAsStudent($student)->getJson('/api/v1/catalog/subjects')->json('data'),
    );

    expect($subjects->firstWhere('code', 'MATHS')['icon_url'])->toBeString()
        ->and($subjects->where('code', '!=', 'MATHS')->pluck('icon_url')->unique()->all())->toBe([null]);
});
