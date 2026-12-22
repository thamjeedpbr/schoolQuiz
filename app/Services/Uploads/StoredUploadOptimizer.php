<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Models\SupportMessage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Spatie\MediaLibrary\Conversions\FileManipulator;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Filesystem;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Gives a file saved earlier what a new upload gets: compression, and a place on
 * the chosen storage. Used by `uploads:optimize`.
 *
 * The old file is removed last, after the new one is written, checked and in use,
 * so stopping at any point leaves a picture that opens.
 */
final class StoredUploadOptimizer
{
    /** Set once compression was tried, so a picture never loses quality twice. */
    public const COMPRESSED = 'compressed';

    public function __construct(
        private readonly UploadCompressor $compressor,
        private readonly Filesystem $files,
        private readonly FileManipulator $conversions,
    ) {}

    /**
     * @return array{before: int, after: int, compressed: bool, moved: bool}
     *
     * @throws Throwable when the file was left as it was
     */
    public function optimize(Media $media, bool $move = true, bool $keepOriginal = false, bool $dryRun = false): array
    {
        $owner = $media->model;

        if (! $owner instanceof HasMedia) {
            throw new RuntimeException('What it belonged to no longer exists.');
        }

        $target = $move ? $this->targetDisk($media) : $media->disk;
        $moving = $target !== $media->disk;
        $try = ! $media->getCustomProperty(self::COMPRESSED, false);
        $result = ['before' => (int) $media->size, 'after' => (int) $media->size, 'compressed' => false, 'moved' => $moving];

        if (! $try && ! $moving) {
            return $result;
        }

        $copy = $this->download($media);
        $smaller = null;

        try {
            $smaller = $try ? $this->compressor->compress($copy, UploadFileAdder::accepts($owner, $media->collection_name, 'image/webp')) : null;
            $source = $smaller->path ?? $copy;
            clearstatcache();
            $result = [...$result, 'before' => (int) filesize($copy), 'after' => (int) filesize($source), 'compressed' => $smaller !== null];

            if (! $dryRun) {
                $this->replace($media, $source, $target, $smaller, $keepOriginal);
            }

            return $result;
        } finally {
            @unlink($copy);

            if ($smaller !== null) {
                @unlink($smaller->path);
            }
        }
    }

    private function replace(Media $media, string $source, string $target, ?CompressedFile $smaller, bool $keepOriginal): void
    {
        $old = clone $media;
        $changesFile = $smaller !== null || $target !== $media->disk;

        // Only remembered when compression is on: off now may be on later.
        if ($smaller !== null || UploadCompressor::enabledFor((string) $media->mime_type)) {
            $media->setCustomProperty(self::COMPRESSED, true);
        }

        if (! $changesFile) {
            $media->saveQuietly();

            return;
        }

        $media->disk = $target;
        $media->conversions_disk = $target;
        $media->size = (int) filesize($source);

        if ($smaller?->extension !== null) {
            $media->file_name = pathinfo($media->file_name, PATHINFO_FILENAME).'.'.$smaller->extension;
            $media->mime_type = 'image/'.$smaller->extension;
        }

        $newPath = $media->getPathRelativeToRoot();
        $overwrites = $target === $old->disk && $newPath === $old->getPathRelativeToRoot();

        $this->files->copyToMediaLibrary($source, $media, null, $media->file_name);

        if (Storage::disk($target)->size($newPath) !== $media->size) {
            throw new RuntimeException('The new copy is not complete.');
        }

        // Deleted or replaced in the panel meanwhile: do not leave the copy behind.
        if (! Media::query()->whereKey($media->getKey())->exists()) {
            Storage::disk($target)->delete($newPath);

            throw new RuntimeException('It was deleted while being processed.');
        }

        // Quietly: MediaLibrary would answer a new file name by renaming the old file.
        $media->saveQuietly();

        try {
            $this->conversions->createDerivedFiles($media);
        } catch (Throwable $e) {
            if (! $overwrites) {
                $media->setRawAttributes($old->getAttributes())->saveQuietly();
                Storage::disk($target)->delete($newPath);
            }

            throw $e;
        }

        if (! $keepOriginal && ! $overwrites) {
            $this->removeOld($old, $target);
        }
    }

    private function removeOld(Media $old, string $target): void
    {
        Storage::disk($old->disk)->delete($old->getPathRelativeToRoot());

        // On the same disk the thumbnails were rewritten in place.
        foreach (array_unique([$old->disk, $old->conversions_disk ?: $old->disk]) as $disk) {
            if ($disk !== $target) {
                // The folder is this file's own: it is named after its id.
                Storage::disk($disk)->deleteDirectory($this->files->getMediaDirectory($old));
            }
        }
    }

    private function targetDisk(Media $media): string
    {
        return $media->model_type === (new SupportMessage)->getMorphClass()
            ? StorageDisks::forPrivateFiles()
            : StorageDisks::forPictures();
    }

    private function download(Media $media): string
    {
        $stream = Storage::disk($media->disk)->readStream($media->getPathRelativeToRoot());

        if (! is_resource($stream)) {
            throw new RuntimeException("The file is missing from {$media->disk}.");
        }

        $copy = (string) tempnam(sys_get_temp_dir(), 'stored-');
        file_put_contents($copy, $stream);
        fclose($stream);

        return $copy;
    }
}
