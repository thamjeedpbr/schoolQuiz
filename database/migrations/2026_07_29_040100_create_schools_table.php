<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The school master list, loaded from a spreadsheet via `php artisan schools:import`.
 *
 * district_id and state_id are denormalised from the sub-district so that school,
 * district and state rankings are single-table group-bys with no joins.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schools', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 20)->unique();
            $table->string('name_en', 255);
            $table->string('name_ml', 255)->nullable();

            $table->foreignId('sub_district_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('district_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('state_id')->nullable()->constrained()->nullOnDelete();

            $table->string('address_line', 255)->nullable();
            $table->string('place', 150)->nullable();
            $table->string('post_office', 150)->nullable();
            $table->string('pincode', 10)->nullable();

            $table->enum('category', ['LP', 'UP', 'HS', 'HSS'])->nullable();
            $table->enum('management', ['govt', 'aided', 'unaided', 'cbse', 'others'])->nullable();
            $table->string('medium', 50)->nullable();

            $table->string('phone', 100)->nullable();
            $table->string('email', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'district_id']);
            $table->index('sub_district_id');
        });

        // Powers the registration dropdown search across both names at once.
        DB::statement('ALTER TABLE schools ADD FULLTEXT school_name_fulltext (name_en, name_ml)');
    }

    public function down(): void
    {
        Schema::dropIfExists('schools');
    }
};
