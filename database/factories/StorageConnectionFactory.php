<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\StorageProvider;
use App\Models\StorageConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<StorageConnection> */
class StorageConnectionFactory extends Factory
{
    /** A working public bucket. */
    public function definition(): array
    {
        return [
            'name' => 'R2 pictures',
            'provider' => StorageProvider::R2,
            'bucket' => 'quiz',
            'region' => 'auto',
            'endpoint' => 'https://acc.r2.cloudflarestorage.com',
            'public_url' => 'https://cdn.example.com',
            'access_key' => 'the-access-key',
            'secret_key' => 'the-secret-key',
            'checked_at' => now(),
        ];
    }
}
