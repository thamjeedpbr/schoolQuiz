<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A student is a child studying under an account, not the account itself.
 *
 * One login (a parent, or an older student's own account) can hold several
 * students. Everything about learning - class, school, medium, exam category,
 * points, XP, answers, rankings - belongs to the STUDENT, never to the account.
 * The account only holds credentials.
 *
 * The counters here are caches: every one can be rebuilt from question_responses
 * and xp_transactions. They exist so the profile screen is a single row read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('students', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('name', 150);
            $table->foreignId('grade_id')->nullable()->constrained()->nullOnDelete();

            $table->foreignId('school_id')->nullable()->constrained()->nullOnDelete();
            $table->string('school_name_other', 255)->nullable();

            // Denormalised from the school, kept in sync by StudentObserver, so
            // every ranking scope is a single-table group-by.
            $table->foreignId('sub_district_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('district_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('state_id')->nullable()->constrained()->nullOnDelete();

            // Derived from the class; locked when the student deliberately switches.
            $table->foreignId('exam_category_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('exam_category_locked')->default(false);

            $table->enum('medium_preference', ['ml', 'en'])->default('ml');
            $table->date('dob')->nullable();
            $table->enum('gender', ['male', 'female', 'other'])->nullable();
            $table->string('avatar', 255)->nullable();
            $table->enum('status', ['active', 'suspended', 'deleted'])->default('active');

            // The one the app opens on. Exactly one per account.
            $table->boolean('is_default')->default(false);

            // Cached progression counters.
            $table->unsignedInteger('points_total')->default(0);
            $table->unsignedInteger('xp_total')->default(0);
            $table->unsignedSmallInteger('level')->default(1);
            $table->unsignedInteger('stars')->default(0);
            $table->unsignedInteger('coins')->default(0);
            $table->unsignedSmallInteger('streak_current')->default(0);
            $table->unsignedSmallInteger('streak_best')->default(0);
            $table->date('last_activity_date')->nullable();
            $table->unsignedInteger('total_answered')->default(0);
            $table->unsignedInteger('total_correct')->default(0);
            $table->unsignedInteger('total_wrong')->default(0);
            $table->decimal('accuracy', 5, 2)->default(0);
            $table->unsignedBigInteger('total_time_ms')->default(0);
            $table->timestamp('last_daily_reward_at')->nullable();
            $table->timestamp('last_active_at')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['grade_id', 'status']);
            $table->index('school_id');
            $table->index('district_id');
            $table->index('state_id');
            $table->index('exam_category_id');
        });

        // Push notifications go to a device, which belongs to the account rather
        // than to any one child using it.
        Schema::create('device_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 255)->unique();
            $table->enum('platform', ['android', 'ios', 'web']);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        // Which student a token acts as. A token issued for one child can never
        // read or write another child's data, because the student is carried by
        // the credential rather than by a request parameter someone could change.
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->foreignId('student_id')->nullable()->after('tokenable_id')
                ->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('personal_access_tokens', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('student_id');
        });

        Schema::dropIfExists('device_tokens');
        Schema::dropIfExists('students');
    }
};
