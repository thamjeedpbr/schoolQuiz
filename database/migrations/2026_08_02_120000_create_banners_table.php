<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Home-screen promotional banners.
 *
 * The one part of the student app an administrator can change without a deploy
 * and without touching the question bank: an announcement, an offer, a nudge
 * towards a subject, each optionally linking somewhere.
 *
 * The artwork is a cut-out illustration held in the media library, not a
 * finished poster: the card's background, text and button are drawn by the app
 * in the house palette, so a banner cannot arrive looking like it belongs to a
 * different product, and the text stays legible and translatable rather than
 * being baked into a picture nobody can re-read in Malayalam.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banners', function (Blueprint $table): void {
            $table->id();

            // All translatable - {"ml": ..., "en": ...} via the Translatable cast.
            $table->json('tag')->nullable();        // the small pill, e.g. "DAILY CHALLENGE"
            $table->json('title');                  // required: also the image's alt text
            $table->json('subtitle')->nullable();
            $table->json('cta_label')->nullable();  // button text; no label means no button

            $table->string('link_url', 500)->nullable();

            $table->unsignedSmallInteger('order')->default(0);
            $table->boolean('is_active')->default(true);

            // A scheduled run. Both nullable: a banner with neither is simply on
            // for as long as it is active, which is the common case.
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();

            $table->timestamps();

            // The feed query is "active, in window, in display order".
            $table->index(['is_active', 'order']);
            $table->index(['starts_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banners');
    }
};
