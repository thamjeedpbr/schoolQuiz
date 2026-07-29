<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;

/**
 * The first administrator, so a fresh install has a way into the panel.
 *
 * Credentials come from config/quiz.php (ADMIN_EMAIL / ADMIN_PASSWORD in .env),
 * falling back to an obvious local default. Change the password before this is
 * reachable from anywhere real.
 */
final class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = (string) config('quiz.admin.email');

        $admin = User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => config('quiz.admin.name'),
                'password' => config('quiz.admin.password'),
                'status' => 'active',
            ],
        );

        $admin->syncRoles(['admin']);

        $this->command->info("Admin panel login: {$email}");
    }
}
