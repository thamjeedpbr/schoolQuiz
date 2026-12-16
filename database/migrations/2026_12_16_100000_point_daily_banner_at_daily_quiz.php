<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The "Daily challenge" banner opened /app/play - the endless feed - so a child
 * who finished it was simply handed more questions. It is the daily quiz: one
 * set a day, then done until midnight.
 *
 * Only a banner still carrying that tag and that link is changed; anything an
 * administrator pointed elsewhere stays.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('banners')->where('link_url', '/app/play')->get() as $banner) {
            $tag = json_decode((string) $banner->tag, true);

            if (! is_array($tag) || strcasecmp(trim((string) ($tag['en'] ?? '')), 'Daily challenge') !== 0) {
                continue;
            }

            $tag['en'] = 'Daily Quiz';

            if (($tag['ml'] ?? null) === 'ദിവസേനയുള്ള വെല്ലുവിളി') {
                $tag['ml'] = 'ദിവസേനയുള്ള ക്വിസ്';
            }

            DB::table('banners')->where('id', $banner->id)->update([
                'tag' => json_encode($tag, JSON_UNESCAPED_UNICODE),
                'link_url' => '/app/play?daily=1',
            ]);
        }
    }

    public function down(): void
    {
        // The old link was the bug; nothing to restore.
    }
};
