<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gender is male or female, or left blank. Any child saved as "other" is
 * cleared to blank before the option is removed from the column.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('students')->where('gender', 'other')->update(['gender' => null]);

        DB::statement("ALTER TABLE students MODIFY gender ENUM('male', 'female') NULL");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE students MODIFY gender ENUM('male', 'female', 'other') NULL");
    }
};
