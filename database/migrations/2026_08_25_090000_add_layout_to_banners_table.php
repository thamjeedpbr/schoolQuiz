<?php

declare(strict_types=1);

use App\Enums\BannerLayout;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lets a banner be one whole picture instead of the house card.
 *
 * The table was built on the rule that artwork is a cut-out and never a finished
 * poster - see the create migration. That rule still holds for `card`, which is
 * the default and what every existing row keeps. `image` is the deliberate
 * exception, for designed artwork that cannot be rebuilt from a heading and a
 * button.
 *
 * Not a style column: two named layouts the app knows how to draw, and still no
 * colour, size or position anywhere in the payload.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('banners', function (Blueprint $table): void {
            $table->string('layout', 20)
                ->default(BannerLayout::Card->value)
                ->after('link_url');
        });
    }

    public function down(): void
    {
        Schema::table('banners', function (Blueprint $table): void {
            $table->dropColumn('layout');
        });
    }
};
