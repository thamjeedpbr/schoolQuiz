<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

final class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            AdminSeeder::class,
            // Before anything creates an account: registration puts every new
            // account on the default plan, which has to exist by then.
            PlanSeeder::class,
            GeographySeeder::class,
            TaxonomySeeder::class,
            // Depends on grades existing, so it runs after TaxonomySeeder.
            ExamCategorySeeder::class,
            QuestionSeeder::class,
            GamificationSeeder::class,
        ]);
    }
}
