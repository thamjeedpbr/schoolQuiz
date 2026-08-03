<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Everything else the Sametham master list publishes about a school.
 *
 * `class_from` / `class_to` are the ones that earn their place immediately.
 * `category` says LP / UP / HS / HSS, which is close but not the same thing: two
 * schools both filed as HSS can run 1-12 and 8-12, and a parent of a class-5 child
 * can only enrol at one of them. 11 and 12 are outside the app's own class list and
 * stored anyway - this describes the school, not what we serve it.
 *
 * The rest is kept because throwing away published facts about a school means
 * scraping a government site again to get them back. The local body completes the
 * `place` column already holding its name; the two constituencies are the natural
 * unit for a "best school in Attingal" board later; coordinates are what a phone
 * needs to sort a school list by how near it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('schools', function (Blueprint $table): void {
            $table->unsignedTinyInteger('class_from')->nullable()->after('medium');
            $table->unsignedTinyInteger('class_to')->nullable()->after('class_from');

            // `place` holds the local body's name; this is what kind of body it is.
            $table->enum('local_body_type', ['panchayat', 'municipality', 'corporation'])
                ->nullable()
                ->after('place');

            $table->string('assembly_constituency', 100)->nullable()->after('local_body_type');
            $table->string('parliament_constituency', 100)->nullable()->after('assembly_constituency');

            // Kerala spans roughly 8.2-12.8 N, 74.8-77.4 E - seven decimal places is
            // about a centimetre, far more than a school's plotted position deserves,
            // but it is what the source gives and rounding it is a decision for later.
            $table->decimal('latitude', 10, 7)->nullable()->after('parliament_constituency');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
        });
    }

    public function down(): void
    {
        Schema::table('schools', function (Blueprint $table): void {
            $table->dropColumn([
                'class_from', 'class_to', 'local_body_type',
                'assembly_constituency', 'parliament_constituency',
                'latitude', 'longitude',
            ]);
        });
    }
};
