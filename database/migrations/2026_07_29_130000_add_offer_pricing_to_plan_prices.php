<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A price to strike through.
 *
 * `amount` stays what the family is actually charged - every payment, renewal
 * and total already reads it, and changing that meaning would be a trap. The new
 * column is the "was" figure shown crossed out beside it.
 *
 * Nullable, because most prices are not on offer. Null means no discount, which
 * is a different thing from a base equal to the price and reads differently in
 * every query.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_prices', function (Blueprint $table): void {
            // Paise, like every other money column here.
            $table->unsignedInteger('base_amount')->nullable()->after('amount');
            $table->unsignedInteger('base_extra_student_amount')->nullable()->after('extra_student_amount');
        });
    }

    public function down(): void
    {
        Schema::table('plan_prices', function (Blueprint $table): void {
            $table->dropColumn(['base_amount', 'base_extra_student_amount']);
        });
    }
};
