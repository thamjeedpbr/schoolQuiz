<?php

declare(strict_types=1);

use App\Actions\TestStorageConnection;
use App\Models\Question;
use App\Models\StorageConnection;
use App\Models\Subject;
use App\Models\User;
use App\Services\Uploads\StorageDisks;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Every kept upload is compressed and saved where an administrator chose, and
 * changing that choice never breaks a file saved before it.
 */
beforeEach(function () {
    $this->seed([RoleSeeder::class, TaxonomySeeder::class, ExamCategorySeeder::class, PlanSeeder::class]);
    $this->admin = User::factory()->admin()->create();
    Storage::fake('public');
    Storage::fake('local');
});

/** A picture with enough detail to be worth compressing; its top-left quarter is red. */
function busyPicture(string $name, int $width, int $height, bool $transparent = false): UploadedFile
{
    // Random blobs, enlarged smoothly: soft like a photo, where PNG is at its worst.
    $blobs = imagecreatetruecolor(60, 60);
    mt_srand(1);

    for ($i = 0; $i < 3600; $i++) {
        imagesetpixel($blobs, $i % 60, intdiv($i, 60), mt_rand(0, 0xFFFFFF));
    }

    $image = imagescale($blobs, $width, $height, IMG_BICUBIC);
    imagealphablending($image, false);
    imagesavealpha($image, true);

    imagefilledrectangle($image, 0, 0, intdiv($width, 2), intdiv($height, 2), (int) imagecolorallocatealpha($image, 255, 0, 0, $transparent ? 127 : 0));

    ob_start();
    str_ends_with($name, '.png') ? imagepng($image) : imagejpeg($image, null, 98);

    return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
}

/** Marks a JPEG as taken with the phone held sideways (EXIF orientation 6). */
function sideways(UploadedFile $jpeg): UploadedFile
{
    $tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00";
    $exif = "Exif\x00\x00".$tiff;
    $body = (string) $jpeg->getContent();

    return UploadedFile::fake()->createWithContent('photo.jpg', substr($body, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($body, 2));
}

function connection(array $attributes = []): StorageConnection
{
    return StorageConnection::factory()->create($attributes);
}

/** @return array<string, mixed> */
function connectionForm(array $changes = []): array
{
    return [
        'name' => 'R2 pictures', 'provider' => 'r2', 'bucket' => 'quiz', 'region' => 'auto',
        'endpoint' => 'https://acc.r2.cloudflarestorage.com', 'public_url' => 'https://cdn.example.com/',
        'folder' => '', 'access_key' => 'the-access-key', 'secret_key' => 'the-secret-key',
        ...$changes,
    ];
}

function connectionTestSays(?string $error): void
{
    test()->mock(TestStorageConnection::class)->shouldReceive('__invoke')->andReturn($error);
}

describe('compression', function () {
    it('scales a picture down and stores it as WebP, keeping transparency', function () {
        $upload = busyPicture('chart.png', 2400, 1200, transparent: true);
        $before = $upload->getSize();

        $media = Subject::query()->firstOrFail()->addMedia($upload)->toMediaCollection(Subject::ICON);
        [$width, $height] = getimagesize($media->getPath());
        $pixel = imagecolorsforindex($image = imagecreatefromwebp($media->getPath()), imagecolorat($image, 20, 20));

        expect($media->file_name)->toBe('chart.webp')
            ->and($media->mime_type)->toBe('image/webp')
            ->and([$width, $height])->toBe([1920, 960])
            ->and($media->size)->toBe(filesize($media->getPath()))->toBeLessThan($before)
            ->and($pixel['alpha'])->toBeGreaterThan(120)
            // Neither the upload nor the smaller copy is left in the temporary folder.
            ->and(is_file($upload->getPathname()))->toBeFalse();
    });

    it('turns a sideways phone photo upright', function () {
        AppSettings::set(AppSettings::IMAGE_FORMAT, 'keep');

        $media = Question::factory()->create()->addMedia(sideways(busyPicture('photo.jpg', 800, 400)))->toMediaCollection(Question::IMAGE);
        [$width, $height] = getimagesize($media->getPath());
        // Turned a quarter clockwise, the red corner moves from top left to top right.
        $pixel = imagecolorsforindex($image = imagecreatefromjpeg($media->getPath()), imagecolorat($image, 390, 10));

        expect([$width, $height])->toBe([400, 800])
            ->and($media->file_name)->toBe('photo.jpg')
            ->and($pixel['red'])->toBeGreaterThan(230)->and($pixel['green'])->toBeLessThan(40);
    });

    it('follows the size, quality and on/off settings', function () {
        $save = fn () => Question::factory()->create()->addMedia(busyPicture('p.jpg', 1000, 500))->toMediaCollection(Question::IMAGE);

        AppSettings::set(AppSettings::IMAGE_MAX_SIDE, 500);
        $fine = $save();
        AppSettings::set(AppSettings::IMAGE_QUALITY, 40);
        $rough = $save();
        AppSettings::set(AppSettings::COMPRESS_IMAGES, false);
        $untouched = $save();

        expect(getimagesize($fine->getPath())[0])->toBe(500)
            ->and($rough->size)->toBeLessThan($fine->size)
            ->and($untouched->file_name)->toBe('p.jpg')
            ->and($untouched->size)->toBe(busyPicture('p.jpg', 1000, 500)->getSize());
    });

    it('stores what it cannot make smaller exactly as it came', function () {
        $small = UploadedFile::fake()->image('dot.png', 20, 20);
        $broken = UploadedFile::fake()->createWithContent('cut.png', substr((string) busyPicture('cut.png', 600, 600)->getContent(), 0, 40000));

        foreach ([$small, $broken] as $upload) {
            $content = $upload->getContent();
            $media = Question::factory()->create()->addMedia($upload)->toMediaCollection(Question::IMAGE);

            expect(file_get_contents($media->getPath()))->toBe($content);
        }
    });

    it('strips editor leftovers from an SVG but not its drawing', function () {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 9 9"><!-- '.str_repeat('note ', 50).' --><metadata><x/></metadata>'
            .'<text><tspan>a</tspan> <tspan>b</tspan></text><path d="M0 0h9"/></svg>';
        $save = fn () => file_get_contents(Subject::query()->firstOrFail()
            ->addMedia(UploadedFile::fake()->createWithContent('i.svg', $svg))->toMediaCollection(Subject::ICON)->getPath());

        expect($save())->toContain('<path d="M0 0h9"/>', '</tspan> <tspan>')->not->toContain('note', 'metadata');

        AppSettings::set(AppSettings::COMPRESS_FILES, false);
        expect($save())->toBe($svg);
    });
});

describe('storage', function () {
    it('sends new pictures to the chosen bucket and leaves old ones where they are', function () {
        $question = Question::factory()->create();
        $old = Question::factory()->create();
        $old->addMedia(busyPicture('old.jpg', 300, 300))->toMediaCollection(Question::IMAGE);

        $disk = connection(['folder' => 'media'])->diskName();
        AppSettings::set(AppSettings::STORAGE_DISK, $disk);
        $url = Storage::disk($disk)->url('1/a.webp');
        Storage::fake($disk);

        $media = $question->addMedia(busyPicture('new.jpg', 300, 300))->toMediaCollection(Question::IMAGE);

        expect($url)->toBe('https://cdn.example.com/media/1/a.webp')
            ->and($media->disk)->toBe($disk)
            ->and($media->conversions_disk)->toBe($disk);
        Storage::disk($disk)->assertExists($media->getPathRelativeToRoot());
        expect($old->fresh()->getFirstMedia(Question::IMAGE)->disk)->toBe('public');
    });

    it('keeps help desk screenshots off the picture storage and serves them from a private bucket', function () {
        $pictures = connection();
        $private = connection(['name' => 'Private', 'public_url' => null]);

        expect(StorageDisks::pictureOptions())->toHaveKeys(['public', $pictures->diskName()])->not->toHaveKey($private->diskName())
            ->and(StorageDisks::privateOptions())->toHaveKeys(['local', $private->diskName()])->not->toHaveKey($pictures->diskName());

        AppSettings::set(AppSettings::STORAGE_DISK, $pictures->diskName());
        expect(StorageDisks::forPrivateFiles())->toBe('local');

        AppSettings::set(AppSettings::PRIVATE_STORAGE_DISK, $private->diskName());
        Storage::fake($private->diskName());

        $url = actingAsStudent(makeStudent())->post('/api/v1/support/tickets', [
            'category' => 'other', 'message' => 'Look', 'attachments' => [busyPicture('screen.png', 400, 800)],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.messages.0.attachments.0.url');

        expect(Storage::disk($private->diskName())->allFiles())->toHaveCount(1);
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/webp');
        $this->get(strtok($url, '?'))->assertForbidden();
    });

    it('falls back to this server when the chosen storage is gone', function () {
        AppSettings::set(AppSettings::STORAGE_DISK, 'cloud_999');

        expect(StorageDisks::forPictures())->toBe('public');
    });

    it('never keeps the keys readable in the database or the cache', function () {
        $connection = connection();
        StorageDisks::register();

        $kept = json_encode([$connection->getAttributes(), Cache::get('storage_connections')]);

        expect($kept)->not->toContain('the-secret-key')->not->toContain('the-access-key')
            ->and(config("filesystems.disks.{$connection->diskName()}.secret"))->toBe('the-secret-key');
    });
});

describe('uploads:optimize', function () {
    /** A picture saved before compression existed, on this server. */
    function oldPicture(string $name = 'old.jpg'): Media
    {
        AppSettings::set(AppSettings::COMPRESS_IMAGES, false);
        $media = Subject::query()->firstOrFail()->addMedia(busyPicture($name, 2400, 1200))->toMediaCollection(Subject::ICON);
        AppSettings::set(AppSettings::COMPRESS_IMAGES, true);

        return $media;
    }

    it('compresses an old picture and moves it, with its thumbnail, to the chosen storage', function () {
        $old = oldPicture();
        $disk = connection()->diskName();
        AppSettings::set(AppSettings::STORAGE_DISK, $disk);
        Storage::fake($disk);

        $this->artisan('uploads:optimize')->assertSuccessful();
        $new = $old->fresh();

        expect($new->disk)->toBe($disk)
            ->and($new->conversions_disk)->toBe($disk)
            ->and($new->file_name)->toBe('old.webp')
            ->and($new->mime_type)->toBe('image/webp')
            ->and($new->size)->toBeLessThan($old->size)->toBe(Storage::disk($disk)->size($new->getPathRelativeToRoot()))
            ->and(Storage::disk('public')->allFiles())->toBe([]);
        Storage::disk($disk)->assertExists($new->getPathRelativeToRoot(Subject::ICON_THUMB));

        // Again: nothing left to do, and no second loss of quality.
        $this->artisan('uploads:optimize')->expectsOutputToContain('Compressed 0 and moved 0 of 1')->assertSuccessful();
        expect($new->fresh()->size)->toBe($new->size);
    });

    it('changes nothing on a dry run, and only what it was asked to otherwise', function () {
        $old = oldPicture();
        $path = $old->getPathRelativeToRoot();
        $row = $old->fresh()->getAttributes();
        $disk = connection()->diskName();
        AppSettings::set(AppSettings::STORAGE_DISK, $disk);
        Storage::fake($disk);

        $this->artisan('uploads:optimize --dry-run')->expectsOutputToContain('Would compress 1 and move 1 of 1')->assertSuccessful();
        expect($old->fresh()->getAttributes())->toBe($row)
            ->and(Storage::disk($disk)->allFiles())->toBe([]);

        $this->artisan('uploads:optimize --compress-only --keep-originals')->assertSuccessful();
        expect($old->fresh())->disk->toBe('public')->file_name->toBe('old.webp');
        Storage::disk('public')->assertExists([$path, $old->fresh()->getPathRelativeToRoot()]);
    });

    it('leaves the original in use when the new storage refuses the file', function () {
        $old = oldPicture();
        $row = $old->fresh()->getAttributes();
        $disk = connection()->diskName();
        AppSettings::set(AppSettings::STORAGE_DISK, $disk);
        $refusing = Mockery::mock(Storage::disk('public'))->makePartial();
        $refusing->shouldReceive('put')->andReturn(false);
        Storage::set($disk, $refusing);

        $this->artisan('uploads:optimize')->expectsOutputToContain('Skipped')->assertFailed();

        expect($old->fresh()->getAttributes())->toBe($row);
        Storage::disk('public')->assertExists($old->getPathRelativeToRoot());
    });

    it('reports a missing file and carries on, and keeps screenshots private', function () {
        Storage::disk('public')->delete(oldPicture()->getPathRelativeToRoot());
        AppSettings::set(AppSettings::COMPRESS_IMAGES, false);
        actingAsStudent(makeStudent())->post('/api/v1/support/tickets', [
            'category' => 'other', 'message' => 'Look', 'attachments' => [busyPicture('screen.png', 400, 800)],
        ], ['Accept' => 'application/json'])->assertCreated();
        AppSettings::set(AppSettings::COMPRESS_IMAGES, true);
        $disk = connection()->diskName();
        AppSettings::set(AppSettings::STORAGE_DISK, $disk);
        Storage::fake($disk);

        $this->artisan('uploads:optimize')->expectsOutputToContain('The file is missing')->assertFailed();

        expect(Media::query()->where('file_name', 'screen.webp')->value('disk'))->toBe('local')
            ->and(Storage::disk($disk)->allFiles())->toBe([]);
    });
});

describe('the connection test', function () {
    it('writes, reads, opens the public address and cleans up', function () {
        $disk = Storage::fake('bucket', ['url' => 'https://cdn.example.com']);
        Storage::shouldReceive('build')->andReturn($disk);
        Http::fake(fn ($request) => Http::response(ltrim((string) parse_url($request->url(), PHP_URL_PATH), '/')));

        expect(app(TestStorageConnection::class)(new StorageConnection(connectionForm())))->toBeNull()
            ->and($disk->allFiles())->toBe([]);
    });

    it('explains a bucket that is not publicly readable', function () {
        $disk = Storage::fake('bucket', ['url' => 'https://cdn.example.com']);
        Storage::shouldReceive('build')->andReturn($disk);
        Http::fake(['*' => Http::response('denied', 403)]);

        expect(app(TestStorageConnection::class)(new StorageConnection(connectionForm())))->toContain('HTTP 403')
            ->and($disk->allFiles())->toBe([]);
    });
});

describe('the panel', function () {
    beforeEach(fn () => $this->actingAs($this->admin));

    it('adds a working connection, which can then be the default', function () {
        connectionTestSays(null);

        $this->post('/admin/settings/storage', connectionForm())->assertSessionHasNoErrors()->assertRedirect('/admin/settings');
        $connection = StorageConnection::query()->firstOrFail();

        $this->get('/admin/settings')->assertOk()->assertSee('R2 pictures')->assertDontSee('the-secret-key');
        $this->get("/admin/settings/storage/{$connection->id}/edit")->assertOk()->assertDontSee('the-secret-key')->assertDontSee('the-access-key');

        $this->put('/admin/settings', [
            'show_answer_explanations' => '0', 'storage_disk' => $connection->diskName(), 'private_storage_disk' => 'local',
            'compress_images' => '1', 'compress_files' => '0', 'image_format' => 'keep', 'image_quality' => '70', 'image_max_side' => '1200',
        ])->assertSessionHasNoErrors();

        expect(StorageDisks::forPictures())->toBe($connection->diskName())
            ->and(AppSettings::imageQuality())->toBe(70)
            ->and(AppSettings::imageMaxSide())->toBe(1200)
            ->and(AppSettings::imageFormat())->toBe('keep')
            ->and(AppSettings::compressFiles())->toBeFalse();
    });

    it('will not use a connection that failed its test, or a public one for screenshots', function () {
        connectionTestSays('AccessDenied: no');
        $this->post('/admin/settings/storage', connectionForm())->assertSessionHasErrors('connection');
        $broken = StorageConnection::query()->firstOrFail();
        $public = connection(['name' => 'Good']);

        $this->put('/admin/settings', ['show_answer_explanations' => '0', 'storage_disk' => $broken->diskName()])->assertSessionHasErrors('storage_disk');
        $this->put('/admin/settings', ['show_answer_explanations' => '0', 'private_storage_disk' => $public->diskName()])->assertSessionHasErrors('private_storage_disk');
        $this->put('/admin/settings', ['show_answer_explanations' => '0', 'image_quality' => '5'])->assertSessionHasErrors('image_quality');
    });

    it('protects storage that is in use', function () {
        $connection = connection();
        AppSettings::set(AppSettings::STORAGE_DISK, $connection->diskName());
        $url = "/admin/settings/storage/{$connection->id}";

        connectionTestSays('InvalidAccessKeyId: no');
        $this->put($url, connectionForm(['bucket' => 'elsewhere', 'public_url' => '']))->assertSessionHasErrors(['bucket', 'public_url']);
        $this->put($url, connectionForm(['access_key' => 'wrong']))->assertSessionHasErrors('connection');
        $this->delete($url)->assertSessionHasErrors('connection');

        expect($connection->fresh())->bucket->toBe('quiz')->access_key->toBe('the-access-key');

        AppSettings::set(AppSettings::STORAGE_DISK, 'public');
        $this->delete($url)->assertSessionHasNoErrors();
        expect(StorageConnection::query()->count())->toBe(0);
    });

    it('keeps the stored keys when they are left blank', function () {
        connectionTestSays(null);
        $connection = connection();

        $this->put("/admin/settings/storage/{$connection->id}", connectionForm(['name' => 'Renamed', 'access_key' => '', 'secret_key' => '']))
            ->assertSessionHasNoErrors();

        expect($connection->fresh())->name->toBe('Renamed')->secret_key->toBe('the-secret-key');
    });

    it('refuses plain http and anyone but an administrator', function () {
        $this->post('/admin/settings/storage', connectionForm(['endpoint' => 'http://acc.example.com']))->assertSessionHasErrors('endpoint');

        $editor = User::factory()->create();
        $editor->assignRole('content_editor');
        $this->actingAs($editor)->get('/admin/settings/storage/create')->assertForbidden();
    });
});
