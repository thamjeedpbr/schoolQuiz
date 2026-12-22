<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Where a storage connection's bucket lives. All of them speak the S3 protocol,
 * so they differ only in the address and region the panel has to ask for.
 */
enum StorageProvider: string
{
    case R2 = 'r2';
    case S3 = 's3';
    case Supabase = 'supabase';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::R2 => 'Cloudflare R2',
            self::S3 => 'Amazon S3',
            self::Supabase => 'Supabase Storage',
            self::Other => 'Other S3-compatible',
        };
    }

    /** Amazon works its address out from the region; everybody else has their own. */
    public function needsEndpoint(): bool
    {
        return $this !== self::S3;
    }

    /** Amazon puts the bucket in the host name; the others all accept it in the path. */
    public function usesPathStyle(): bool
    {
        return $this !== self::S3;
    }

    /** @return array{region: string, endpoint: string, public_url: string, keys: string} examples for the form */
    public function hints(): array
    {
        return match ($this) {
            self::R2 => [
                'region' => 'auto',
                'endpoint' => 'https://<account id>.r2.cloudflarestorage.com',
                'public_url' => 'https://pub-xxxx.r2.dev, or your own domain connected to the bucket',
                'keys' => 'Cloudflare → R2 → Manage API tokens → a token with Object Read & Write.',
            ],
            self::S3 => [
                'region' => 'ap-south-1',
                'endpoint' => 'leave empty',
                'public_url' => 'https://<bucket>.s3.<region>.amazonaws.com, or your CloudFront address',
                'keys' => 'AWS → IAM → a user allowed to get, put, list and delete in this bucket.',
            ],
            self::Supabase => [
                'region' => 'ap-south-1 (shown beside the S3 endpoint)',
                'endpoint' => 'https://<project>.storage.supabase.co/storage/v1/s3',
                'public_url' => 'https://<project>.supabase.co/storage/v1/object/public/<bucket>',
                'keys' => 'Supabase → Storage → S3 configuration → New access key.',
            ],
            self::Other => [
                'region' => 'as the provider names it, e.g. us-east-1',
                'endpoint' => 'https://s3.<region>.example.com',
                'public_url' => 'the address the bucket\'s files open at in a browser',
                'keys' => 'Works with Backblaze, DigitalOcean Spaces, Wasabi, MinIO and similar: use an S3 access key and secret from them.',
            ],
        };
    }

    /** @return array<string, string> */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $p): array => [$p->value => $p->label()])->all();
    }
}
