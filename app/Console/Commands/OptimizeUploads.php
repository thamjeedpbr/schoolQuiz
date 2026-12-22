<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Uploads\StorageDisks;
use App\Services\Uploads\StoredUploadOptimizer;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * Compresses files uploaded before compression existed, and moves everything to
 * the storage chosen under Settings -> Uploads and storage.
 *
 * Safe to run again, or to stop: finished files are skipped and an unfinished one
 * keeps its original.
 */
final class OptimizeUploads extends Command
{
    protected $signature = 'uploads:optimize
        {--dry-run : Report what would change, and change nothing}
        {--compress-only : Compress, but leave every file on the storage it is on}
        {--keep-originals : Do not delete the old files afterwards}';

    protected $description = 'Compress uploads saved earlier and move them to the storage chosen in Settings';

    public function handle(StoredUploadOptimizer $optimizer): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $move = ! $this->option('compress-only');
        $total = Media::query()->count();

        if ($move) {
            $this->line('Pictures go to: '.StorageDisks::pictureOptions()[StorageDisks::forPictures()]);
            $this->line('Help desk screenshots go to: '.StorageDisks::privateOptions()[StorageDisks::forPrivateFiles()]);
        }

        $before = $after = $compressed = $moved = 0;
        $problems = [];
        $bar = $this->output->createProgressBar($total);

        foreach (Media::query()->with('model')->lazyById(100) as $media) {
            try {
                $done = $optimizer->optimize($media, $move, (bool) $this->option('keep-originals'), $dryRun);
                $before += $done['before'];
                $after += $done['after'];
                $compressed += (int) $done['compressed'];
                $moved += (int) $done['moved'];
            } catch (Throwable $e) {
                $problems[] = "#{$media->id} {$media->file_name}: {$e->getMessage()}";
            }

            $bar->advance();
        }

        $bar->finish();
        $this->newLine(2);

        $this->info(($dryRun ? 'Would compress ' : 'Compressed ')."{$compressed} and ".($dryRun ? 'move ' : 'moved ')."{$moved} of {$total} files: "
            .Number::fileSize($before, 1).' -> '.Number::fileSize($after, 1).'.');

        foreach ($problems as $problem) {
            $this->warn("Skipped {$problem}");
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
