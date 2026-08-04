<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a category shows on the registration form as available or as "coming
 * soon" - deliberately separate from `is_active`, which governs whether the
 * category is usable at all (question tagging, category derivation, rankings).
 * A category can be unpublished but still active: content can be built up
 * against USS or NMMS before either is opened to sign-ups.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('exam_categories', function (Blueprint $table): void {
            $table->boolean('is_published')->default(false)->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('exam_categories', function (Blueprint $table): void {
            $table->dropColumn('is_published');
        });
    }
};
