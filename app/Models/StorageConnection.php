<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\StorageProvider;
use App\Services\Uploads\StorageDisks;
use Illuminate\Support\Carbon;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * One cloud bucket uploads can be kept in, set up from the panel (Settings ->
 * Uploads and storage). Services\Uploads\StorageDisks turns each into a
 * filesystem disk.
 *
 * Every `media` row names the disk its file is on, so files stay readable where
 * they are when the default changes - and a connection holding files must not be
 * deleted or pointed at another bucket.
 *
 * @property int $id
 * @property string $name
 * @property StorageProvider $provider
 * @property string $bucket
 * @property string $region
 * @property string|null $endpoint
 * @property string|null $folder
 * @property string|null $public_url
 * @property string $access_key
 * @property string $secret_key
 * @property Carbon|null $checked_at
 * @property string|null $last_error
 */
final class StorageConnection extends BaseModel
{
    protected $fillable = [
        'name', 'provider', 'bucket', 'region', 'endpoint', 'folder', 'public_url',
        'access_key', 'secret_key', 'checked_at', 'last_error',
    ];

    /** @var list<string> */
    protected $hidden = ['access_key', 'secret_key'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'provider' => StorageProvider::class,
            'access_key' => 'encrypted',
            'secret_key' => 'encrypted',
            'checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        self::saved(fn () => StorageDisks::refresh());
        self::deleted(fn () => StorageDisks::refresh());
    }

    public function diskName(): string
    {
        return StorageDisks::PREFIX.$this->id;
    }

    /** Whether its files open for anyone - what pictures need and screenshots must not have. */
    public function isPublic(): bool
    {
        return filled($this->public_url);
    }

    /** Whether the last test passed. */
    public function works(): bool
    {
        return $this->checked_at !== null && $this->last_error === null;
    }

    public function fileCount(): int
    {
        return Media::query()
            ->where('disk', $this->diskName())
            ->orWhere('conversions_disk', $this->diskName())
            ->count();
    }

    /** Whether new uploads go here. */
    public function isChosen(): bool
    {
        return in_array($this->diskName(), [StorageDisks::forPictures(), StorageDisks::forPrivateFiles()], true);
    }
}
