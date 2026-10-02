<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A human has checked this question: the wording, the options and which one is
 * right.
 *
 * Separate from `approved_*`, which records who PUBLISHED it. Publishing decides
 * that students see a question; verifying says somebody has read it and the
 * answer key is correct. An AI draft or a bulk import can be published and still
 * be unverified, and the listing shows the difference.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->timestamp('verified_at')->nullable()->after('approved_at');
            $table->foreignId('verified_by')->nullable()->after('verified_at')
                ->constrained('users')->nullOnDelete();

            // The listing's "unverified only" filter.
            $table->index('verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('verified_by');
            $table->dropIndex(['verified_at']);
            $table->dropColumn('verified_at');
        });
    }
};
