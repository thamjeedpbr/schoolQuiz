<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Enums\StorageProvider;
use App\Models\StorageConnection;
use App\Support\AppSettings;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Turns the panel's storage connections into filesystem disks (`cloud_<id>`) and
 * answers which disk a new upload goes to.
 *
 * Pictures and private files are chosen separately on purpose. A question's
 * picture must open for anyone; a help desk screenshot must not, and media paths
 * are guessable (`/123/file.png`), so a bucket with a public address is never
 * offered for screenshots.
 */
final class StorageDisks
{
    public const PREFIX = 'cloud_';

    /** The server's own disks, used until an administrator picks another. */
    public const LOCAL_PUBLIC = 'public';

    public const LOCAL_PRIVATE = 'local';

    private const CACHE_KEY = 'storage_connections';

    /**
     * Adds every connection to `filesystems.disks`. Runs when the filesystem is
     * first used and before each queued job, so a long-running worker sees changes.
     */
    public static function register(): void
    {
        try {
            /** @var list<array<string, mixed>> $rows */
            $rows = Cache::rememberForever(self::CACHE_KEY, fn (): array => DB::table('storage_connections')
                ->get()
                // Raw columns: the keys stay encrypted in the cache.
                ->map(fn (object $row): array => (array) $row)
                ->all());
        } catch (QueryException) {
            return; // Not migrated yet: only the server's own disks exist.
        }

        foreach ($rows as $row) {
            $disk = self::PREFIX.$row['id'];
            $config = self::config([
                ...$row,
                'access_key' => self::decrypt($row['access_key']),
                'secret_key' => self::decrypt($row['secret_key']),
            ]);

            if (config("filesystems.disks.{$disk}") !== $config) {
                config(["filesystems.disks.{$disk}" => $config]);
                Storage::forgetDisk($disk);
            }
        }
    }

    public static function refresh(): void
    {
        Cache::forget(self::CACHE_KEY);
        self::register();
    }

    /** @return array<string, mixed> the disk a connection describes, saved or not */
    public static function configFor(StorageConnection $connection): array
    {
        return self::config([
            'provider' => $connection->provider->value,
            'bucket' => $connection->bucket,
            'region' => $connection->region,
            'endpoint' => $connection->endpoint,
            'folder' => $connection->folder,
            'public_url' => $connection->public_url,
            'access_key' => $connection->access_key,
            'secret_key' => $connection->secret_key,
        ]);
    }

    /** Where pictures anyone may open are saved. */
    public static function forPictures(): string
    {
        return self::known(AppSettings::storageDisk(), self::LOCAL_PUBLIC);
    }

    /** Where help desk screenshots are saved. */
    public static function forPrivateFiles(): string
    {
        return self::known(AppSettings::privateStorageDisk(), self::LOCAL_PRIVATE);
    }

    /** @return array<string, string> disk => label, for the "pictures" choice */
    public static function pictureOptions(): array
    {
        return self::options(true, self::forPictures(), self::LOCAL_PUBLIC);
    }

    /** @return array<string, string> disk => label, for the "private files" choice */
    public static function privateOptions(): array
    {
        return self::options(false, self::forPrivateFiles(), self::LOCAL_PRIVATE);
    }

    /**
     * This server, every connection of the right kind whose last test passed, and
     * whatever is chosen now - a failed re-test must not silently change it.
     *
     * @return array<string, string>
     */
    private static function options(bool $public, string $current, string $local): array
    {
        $connections = StorageConnection::query()->orderBy('name')->get()
            ->filter(fn (StorageConnection $c): bool => $c->isPublic() === $public
                && ($c->works() || $c->diskName() === $current))
            ->mapWithKeys(fn (StorageConnection $c): array => [$c->diskName() => "{$c->name} ({$c->provider->label()})"])
            ->all();

        $options = [$local => 'This server', ...$connections];

        return [...$options, $current => $options[$current] ?? "{$current} (set in .env)"];
    }

    private static function known(string $disk, string $fallback): string
    {
        self::register();

        return config("filesystems.disks.{$disk}") === null ? $fallback : $disk;
    }

    /**
     * @param  array<string, mixed>  $c
     * @return array<string, mixed>
     */
    private static function config(array $c): array
    {
        return [
            'driver' => 's3',
            'key' => $c['access_key'],
            'secret' => $c['secret_key'],
            'region' => $c['region'],
            'bucket' => $c['bucket'],
            'url' => $c['public_url'],
            'endpoint' => $c['endpoint'],
            'root' => (string) $c['folder'],
            'use_path_style_endpoint' => StorageProvider::from((string) $c['provider'])->usesPathStyle(),
            // The SDK now adds checksums by default that some S3-compatible services refuse.
            'request_checksum_calculation' => 'when_required',
            'response_checksum_validation' => 'when_required',
            'http' => ['connect_timeout' => 5, 'timeout' => 60],
            'throw' => false,
            'report' => true,
        ];
    }

    /**
     * Null after an APP_KEY change: uploads there fail until the keys are typed
     * again, but the links to pictures already in the bucket keep working.
     */
    private static function decrypt(string $value): ?string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return null;
        }
    }
}
