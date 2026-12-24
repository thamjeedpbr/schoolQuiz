<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Saved notification templates, and the starter set.
 *
 * The starters are written here and not by a seeder because a migration runs
 * exactly once on the live server: a deploy brings them, and no later deploy
 * can put back wording an administrator has changed. More starters later are a
 * new migration.
 *
 * `push_broadcasts.sent_from_id` is the scheduled notification a "send now" was
 * a copy of, which is how a second press is recognised.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('push_templates', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 40)->nullable()->unique();
            // Enums\PushMoment.
            $table->string('moment', 20)->default('other');
            $table->json('title');
            $table->json('body');
            // Enums\PushDestination.
            $table->string('destination', 40)->default('home');
            $table->boolean('is_active')->default(true);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('push_broadcasts', function (Blueprint $table): void {
            // No foreign key: it is only a note of where this one came from.
            $table->unsignedBigInteger('sent_from_id')->nullable()->after('repeat_until')->index();
        });

        $now = now();

        DB::table('push_templates')->insert(array_map(fn (array $t): array => [
            'key' => $t[0],
            'moment' => $t[1],
            'destination' => $t[2],
            'title' => json_encode(['ml' => $t[3], 'en' => $t[5]], JSON_UNESCAPED_UNICODE),
            'body' => json_encode(['ml' => $t[4], 'en' => $t[6]], JSON_UNESCAPED_UNICODE),
            'created_at' => $now,
            'updated_at' => $now,
        ], self::starters()));
    }

    public function down(): void
    {
        Schema::table('push_broadcasts', function (Blueprint $table): void {
            $table->dropIndex(['sent_from_id']);
            $table->dropColumn('sent_from_id');
        });

        Schema::dropIfExists('push_templates');
    }

    /**
     * Key, moment, destination, then title and message in Malayalam and English.
     *
     * Read by children and by parents: playful, never scolding, and nothing that
     * is only true of some families, because everyone in the audience gets it.
     *
     * @return list<array{string, string, string, string, string, string, string}>
     */
    private static function starters(): array
    {
        return [
            ['play_together', 'play', 'home',
                'മോനൂസേ, മോളൂസേ, ഒരു ഗെയിം കളിച്ചാലോ? 😄',
                'അഞ്ച് മിനിറ്റ് മതി. ചോദ്യങ്ങൾ റെഡി, ഇനി നിങ്ങൾ വന്നാൽ മാത്രം മതി!',
                'Psst, fancy a quick game? 😄',
                'Five minutes is plenty. The questions are ready, all we need is you!'],
            ['play_challenge', 'play', 'home',
                'എന്താ ചങ്ങാതീ, ഒരു കൈ നോക്കുന്നോ? 😎',
                '"ഞങ്ങളെ തോൽപ്പിക്കാമോ?" എന്ന് ചോദ്യങ്ങൾ. വന്നു കാണിച്ചു കൊടുക്കൂ!',
                'Hey friend, want to have a go? 😎',
                '"Can you beat us?" ask the questions. Come and show them!'],
            ['play_brain_tea', 'play', 'home',
                'തലച്ചോറിനും വേണ്ടേ ഒരു ചായ? ☕',
                'രണ്ട് ചോദ്യം, ഒരു ചിരി. ബുദ്ധി ഉഷാറാകാൻ ഇത്രയും മതി!',
                'Tea break for your brain? ☕',
                'Two questions and one smile. That is all it takes to wake it up!'],
            ['play_bored', 'play', 'home',
                'ബോറടി മാറ്റാൻ ഒരു സൂത്രമുണ്ട്! 😜',
                'ആപ്പ് തുറക്കൂ, ഒരു ചോദ്യത്തിന് ഉത്തരം പറയൂ. ബോറടി പമ്പ കടക്കും!',
                'We know a trick to beat boredom! 😜',
                'Open the app and answer one question. Boredom will run away!'],
            ['play_rankings', 'play', 'leaderboards',
                'റാങ്കിങ്ങിൽ ആരാ മുന്നിൽ? 🏆',
                'ഒന്ന് എത്തിനോക്കൂ. അടുത്ത സ്ഥാനം നിങ്ങളെ നോക്കി കണ്ണിറുക്കുന്നുണ്ട്!',
                'Who is on top of the rankings? 🏆',
                'Take a peek. The next place up is winking at you!'],

            ['daily_hot', 'daily_quiz', 'daily_quiz',
                'ഇന്നത്തെ ഡെയ്‌ലി ക്വിസ് ചൂടോടെ! 🔥',
                'ചൂടാറും മുമ്പേ വന്നു കളിക്കൂ. ശരിയുത്തരത്തിന് കൂടുതൽ പോയിന്റ്!',
                'Today\'s Daily Quiz, hot and fresh! 🔥',
                'Come and play before it cools down. Right answers earn extra points!'],
            ['daily_puttu', 'daily_quiz', 'daily_quiz',
                'പുട്ടിന് പീര പോലെ, ദിവസത്തിന് ക്വിസ്! 😋',
                'ഇന്നത്തെ ഡെയ്‌ലി ക്വിസ് റെഡി. വരൂ, ഒരു കൈ നോക്കാം!',
                'Puttu needs coconut, a day needs a quiz! 😋',
                'Today\'s Daily Quiz is ready. Come and have a go!'],

            ['streak_plant', 'streak', 'daily_quiz',
                'സ്ട്രീക്കിന് ഇന്ന് വെള്ളമൊഴിച്ചോ? 🌱',
                'ദിവസവും കുറച്ചു കളിച്ചാൽ മതി, സ്ട്രീക്ക് ചെടി പോലെ വളരും!',
                'Watered your streak today? 🌱',
                'Play a little every day and watch it grow like a plant!'],
            ['streak_one', 'streak', 'daily_quiz',
                'ഒരു ദിവസം, ഒരു കളി, ഒരു സ്ട്രീക്ക്! ⚡',
                'ഇന്നത്തെ ചോദ്യങ്ങൾ കാത്തിരിക്കുന്നു. കളിച്ചാൽ ഇന്നത്തെ കാര്യം സെറ്റ്!',
                'One day, one game, one streak! ⚡',
                'Today\'s questions are waiting. Play and you are all set!'],

            ['away_hello', 'away', 'home',
                'ഹലോ, അവിടെ ആരെങ്കിലുമുണ്ടോ? 👀',
                'ചോദ്യങ്ങൾ ഇവിടെ പാട്ടും പാടി കാത്തിരിപ്പാണ്. ഒന്ന് വന്നു നോക്കൂ!',
                'Hello, is anybody there? 👀',
                'The questions are humming a tune while they wait. Come and say hi!'],
            ['away_welcome', 'away', 'home',
                'കണ്ടിട്ട് കുറച്ചായല്ലോ! 🤗',
                'നിർത്തിയ ഇടത്തു നിന്ന് തുടങ്ങാം. നേടിയ പോയിന്റെല്ലാം ഭദ്രം!',
                'Long time no see! 🤗',
                'Pick up right where you stopped. All the points you earned are safe!'],

            ['new_arrived', 'new_questions', 'new_questions',
                'പുത്തൻ ചോദ്യങ്ങൾ എത്തിപ്പോയ്! 🎉',
                'പെട്ടി ഇപ്പോൾ പൊട്ടിച്ചതേയുള്ളൂ. ആദ്യം ഉത്തരം പറയുന്നത് നിങ്ങളാകുമോ?',
                'Brand-new questions have landed! 🎉',
                'We only just opened the box. Will you be the first to answer?'],
            ['new_xp', 'new_questions', 'new_questions',
                'പുതിയ ചോദ്യങ്ങൾ, എക്സ്ട്രാ XP! ✨',
                'പുതിയ ചോദ്യത്തിന് ആദ്യ തവണ തന്നെ ശരിയുത്തരം പറഞ്ഞാൽ എക്സ്ട്രാ XP!',
                'New questions, extra XP! ✨',
                'Get a new question right first time and earn extra XP!'],

            ['weekend_fun', 'weekend', 'home',
                'അവധിയല്ലേ, ഒന്ന് അടിച്ചുപൊളിച്ചാലോ? 🥳',
                'കളിയും ചിരിയും കൂടെ കുറച്ച് ക്വിസും. ഈ അവധി കളറാക്കാം!',
                'It is a holiday, let\'s have some fun! 🥳',
                'A little play, a few laughs and a quick quiz. Ready?'],
            ['weekend_sunday', 'weekend', 'home',
                'ഞായറാഴ്ച സ്പെഷ്യൽ: ഊണ്, ഉറക്കം, ക്വിസ്! 😴',
                'ഊണും ഉറക്കവും കഴിഞ്ഞെങ്കിൽ ഇനി ക്വിസിന്റെ ഊഴം!',
                'Sunday special: lunch, nap, quiz! 😴',
                'Done with the first two? Then it is quiz time!'],

            ['exam_ready', 'exam', 'home',
                'പരീക്ഷയോ? നമുക്ക് കളിച്ചു പഠിക്കാം! 💪',
                'ദിവസവും കുറച്ച് ചോദ്യങ്ങൾ മതി. കൂടെ ഞങ്ങളുണ്ട്!',
                'Exam coming? Let\'s play and learn! 💪',
                'A few questions every day is enough. We are right beside you!'],
            ['exam_best', 'exam', 'home',
                'പരീക്ഷയ്ക്ക് ഓൾ ദി ബെസ്റ്റ്! 🍀',
                'ആഴത്തിലൊരു ശ്വാസം, മുഖത്തൊരു ചിരി. പഠിച്ചതെല്ലാം കൂടെയുണ്ട്!',
                'All the best for your exam! 🍀',
                'Deep breath, big smile. Everything you learnt is with you!'],

            ['evening_tea', 'evening', 'home',
                'സ്കൂൾ വിട്ടു, ചായ കുടിച്ചു, ഇനിയോ? 🍌',
                'ഇനി ഒരു കുഞ്ഞു ക്വിസ്! അഞ്ച് മിനിറ്റ് മതി.',
                'School is over, snacks are done, now what? 🍌',
                'Now a tiny quiz! Five minutes is all it takes.'],
            ['evening_goodnight', 'evening', 'home',
                'ഉറങ്ങും മുമ്പ് ഒരു കുഞ്ഞു ചോദ്യം? 🌙',
                'ഒരു ചോദ്യം, ഒരു ചിരി, പിന്നെ സുഖനിദ്ര!',
                'One tiny question before bed? 🌙',
                'One question, one smile, then sweet dreams!'],
        ];
    }
};
