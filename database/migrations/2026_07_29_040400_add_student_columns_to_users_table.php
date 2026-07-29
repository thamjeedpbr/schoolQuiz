<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Student-specific columns on users.
 *
 * school_id is nullable - a student may register without picking a school, and can
 * type a name into school_name_other instead.
 *
 * sub_district_id / district_id / state_id are denormalised from the school and
 * exam_category_id is derived from the class. Both are kept in sync by UserObserver.
 * Carrying them on the row is what turns every ranking scope into a single-table
 * group-by with no joins.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('grade_id')->nullable()->after('phone')
                ->constrained()->nullOnDelete();

            $table->foreignId('school_id')->nullable()->after('grade_id')
                ->constrained()->nullOnDelete();
            $table->string('school_name_other', 255)->nullable()->after('school_id');

            // Denormalised from the school.
            $table->foreignId('sub_district_id')->nullable()->after('school_name_other')
                ->constrained()->nullOnDelete();
            $table->foreignId('district_id')->nullable()->after('sub_district_id')
                ->constrained()->nullOnDelete();
            $table->foreignId('state_id')->nullable()->after('district_id')
                ->constrained()->nullOnDelete();

            // Derived from the class via exam_category_grade. `locked` is set when a
            // student deliberately overrides it, so re-deriving never stomps them.
            $table->foreignId('exam_category_id')->nullable()->after('state_id')
                ->constrained()->nullOnDelete();
            $table->boolean('exam_category_locked')->default(false)->after('exam_category_id');

            $table->enum('medium_preference', ['ml', 'en'])->default('ml')->after('exam_category_locked');
            $table->date('dob')->nullable()->after('medium_preference');
            $table->enum('gender', ['male', 'female', 'other'])->nullable()->after('dob');
            $table->string('avatar', 255)->nullable()->after('gender');
            $table->enum('status', ['active', 'suspended', 'deleted'])->default('active')->after('avatar');
            $table->timestamp('last_active_at')->nullable()->after('status');

            $table->index(['grade_id', 'status']);
            $table->index('school_id');
            $table->index('district_id');
            $table->index('state_id');
            $table->index('exam_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('grade_id');
            $table->dropConstrainedForeignId('school_id');
            $table->dropConstrainedForeignId('sub_district_id');
            $table->dropConstrainedForeignId('district_id');
            $table->dropConstrainedForeignId('state_id');
            $table->dropConstrainedForeignId('exam_category_id');

            $table->dropColumn([
                'school_name_other', 'exam_category_locked', 'medium_preference',
                'dob', 'gender', 'avatar', 'status', 'last_active_at',
            ]);
        });
    }
};
