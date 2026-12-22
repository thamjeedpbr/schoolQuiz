<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\StorageConnection;
use App\Services\Uploads\StorageDisks;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Proves a storage connection by using it: writes a small file, reads it back,
 * opens it at its public address when it has one, and removes it.
 */
class TestStorageConnection
{
    /** @return string|null what went wrong, or null when everything worked */
    public function __invoke(StorageConnection $connection): ?string
    {
        $path = 'connection-test/'.Str::uuid().'.txt';
        $disk = null;

        try {
            $disk = Storage::build([...StorageDisks::configFor($connection), 'throw' => true, 'report' => false]);

            $disk->put($path, $path);

            if ($disk->get($path) !== $path) {
                return 'The file read back was not the one written.';
            }

            if ($connection->isPublic()) {
                $response = Http::timeout(10)->connectTimeout(5)->withoutRedirecting()->get($disk->url($path));

                if (! $response->successful() || $response->body() !== $path) {
                    return "Saving works, but the file does not open at the public address (HTTP {$response->status()}). "
                        .'Check the address, and that the bucket allows public reading.';
                }
            }

            $disk->delete($path);

            return null;
        } catch (Throwable $e) {
            return self::explain($e);
        } finally {
            // Whatever failed above, leave nothing behind in their bucket.
            rescue(fn () => $disk?->delete($path), report: false);
        }
    }

    /** The provider's own reason, which Flysystem wraps in several layers of ours. */
    private static function explain(Throwable $e): string
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof AwsException && filled($cause->getAwsErrorCode())) {
                return Str::limit(trim("{$cause->getAwsErrorCode()}: {$cause->getAwsErrorMessage()}", ': '), 400);
            }
        }

        return Str::limit($e->getMessage(), 400);
    }
}
