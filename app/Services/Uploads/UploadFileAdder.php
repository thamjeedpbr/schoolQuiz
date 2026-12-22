<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\FileAdder;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * The one door every kept upload goes through - panel, app, AI connector and
 * seeders all call `addMedia()`. It compresses the file and picks the disk an
 * administrator chose, so no screen has to remember either.
 *
 * Bound over MediaLibrary's own FileAdder in AppServiceProvider.
 */
final class UploadFileAdder extends FileAdder
{
    public function toMediaCollection(string $collectionName = 'default', string $diskName = ''): Media
    {
        $original = $this->pathToFile;

        // Files already on a disk are MediaLibrary's own business.
        $smaller = is_file($original)
            ? app(UploadCompressor::class)->compress($original, $this->subject !== null && self::accepts($this->subject, $collectionName, 'image/webp'))
            : null;

        if ($smaller === null) {
            return parent::toMediaCollection($collectionName, $diskName);
        }

        $keepOriginal = $this->preserveOriginal;

        $this->pathToFile = $smaller->path;
        $this->fileSize = null;
        $this->customProperties[StoredUploadOptimizer::COMPRESSED] = true;
        $this->preserveOriginal = false; // the temporary copy, always removed

        if ($smaller->extension !== null) {
            $this->fileName = pathinfo($this->fileName, PATHINFO_FILENAME).'.'.$smaller->extension;
        }

        try {
            $media = parent::toMediaCollection($collectionName, $diskName);
        } catch (Throwable $e) {
            @unlink($smaller->path);

            throw $e;
        }

        if (! $keepOriginal) {
            @unlink($original);
        }

        return $media;
    }

    protected function determineDiskName(string $diskName, string $collectionName): string
    {
        return $diskName !== '' || ($this->getMediaCollection($collectionName)->diskName ?? '') !== ''
            ? parent::determineDiskName($diskName, $collectionName)
            : StorageDisks::forPictures();
    }

    /** Whether this collection may hold that kind of file. */
    public static function accepts(HasMedia $owner, string $collectionName, string $mime): bool
    {
        $accepted = $owner->getMediaCollection($collectionName)->acceptsMimeTypes ?? [];

        return $accepted === [] || in_array($mime, $accepted, true);
    }
}
