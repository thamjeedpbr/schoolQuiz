<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\AppScreen;
use App\Enums\PhoneVerificationMethod;
use App\Enums\RankScope;
use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Site-wide switches an administrator changes from the panel.
 *
 * A key with no `settings` row falls back to `config('quiz.settings.<key>')`, so
 * the default lives with every other tunable and a fresh install needs no seed.
 * Values are cached forever and dropped on every write, because they are read on
 * every answer and change perhaps once a term.
 */
final class AppSettings
{
    public const SHOW_ANSWER_EXPLANATIONS = 'show_answer_explanations';

    public const EXTRA_STUDENTS_ENABLED = 'extra_students_enabled';

    public const PHONE_VERIFICATION_METHOD = 'phone_verification_method';

    public const REQUIRE_COMPLETE_PROFILE = 'require_complete_profile';

    public const CERTIFICATES_ENABLED = 'certificates_enabled';

    public const CERTIFICATE_RANK_LIMIT = 'certificate_rank_limit';

    /** One setting per board: `home_certificate_rank_state`, `..._school` and so on. */
    public const HOME_CERTIFICATE_RANK = 'home_certificate_rank';

    public const WHATSAPP_ASSISTANT = 'whatsapp_assistant';

    public const WHATSAPP_QUIZ_STYLE = 'whatsapp_quiz_style';

    public const WHATSAPP_REGISTER_STYLE = 'whatsapp_register_style';

    public const LEVEL_ENDLESS_STEP = 'level_endless_step';

    public const STORAGE_DISK = 'storage_disk';

    public const PRIVATE_STORAGE_DISK = 'private_storage_disk';

    public const COMPRESS_IMAGES = 'compress_images';

    public const IMAGE_FORMAT = 'image_format';

    public const IMAGE_QUALITY = 'image_quality';

    public const IMAGE_MAX_SIDE = 'image_max_side';

    public const COMPRESS_FILES = 'compress_files';

    public const DAILY_QUIZ_REMINDER = 'daily_quiz_reminder';

    public const DAILY_QUIZ_REMINDER_TIME = 'daily_quiz_reminder_time';

    public const DAILY_QUIZ_REMINDER_TITLE = 'daily_quiz_reminder_title';

    public const DAILY_QUIZ_REMINDER_BODY = 'daily_quiz_reminder_body';

    public const SCREENSHOT_BLOCKED_SCREENS = 'screenshot_blocked_screens';

    private const CACHE_KEY = 'app_settings';

    /** Whether students see a question's explanation after answering it. */
    public static function showAnswerExplanations(): bool
    {
        return (bool) self::get(self::SHOW_ANSWER_EXPLANATIONS);
    }

    /**
     * Whether families may buy, and administrators grant, child slots beyond
     * what a plan includes. Off: no extra-child price is shown or charged, and
     * checkout refuses one. Slots already on a subscription are honoured.
     */
    public static function extraStudentsEnabled(): bool
    {
        // Retired: every child now carries their own plan, so there is no
        // family plan to add a child to. Kept so old settings rows read as off.
        return false;
    }

    /**
     * Whether the API refuses learning endpoints (PROFILE_INCOMPLETE) to an
     * account missing its WhatsApp number, or a student missing a gender or
     * school. Off by default: only switch it on once every app build in use has
     * the "Complete your profile" screen, or those families are stuck.
     */
    public static function requireCompleteProfile(): bool
    {
        return (bool) self::get(self::REQUIRE_COMPLETE_PROFILE);
    }

    /**
     * Whether students are offered ranking certificates - the congratulations on
     * the home screen and the certificate button on the leaderboard. Off: both
     * endpoints answer with nothing to certify, and the app draws neither.
     */
    public static function certificatesEnabled(): bool
    {
        return (bool) self::get(self::CERTIFICATES_ENABLED);
    }

    /**
     * The lowest place the leaderboard's certificate is offered for (10 = 1st
     * to 10th), or null for no limit - stored as -1, the default. The home
     * screen's congratulations have their own limit for each board
     * (homeCertificateRank()) whatever this says.
     */
    public static function certificateRankLimit(): ?int
    {
        $limit = (int) self::get(self::CERTIFICATE_RANK_LIMIT);

        return $limit > 0 ? $limit : null;
    }

    public static function homeCertificateRankKey(RankScope $scope): string
    {
        return self::HOME_CERTIFICATE_RANK.'_'.$scope->value;
    }

    /**
     * The lowest place on this board the home screen congratulates a child for
     * (5 = 1st to 5th). `quiz.ranking.certificate_max_rank` (10) until an
     * administrator sets one.
     */
    public static function homeCertificateRank(RankScope $scope): int
    {
        return max(1, (int) (self::get(self::homeCertificateRankKey($scope)) ?? config('quiz.ranking.certificate_max_rank')));
    }

    /**
     * Whether the WhatsApp assistant answers - the admin's switch, AND QuikPair
     * connected and able to receive (its interactive messages and its signed
     * webhook are what the assistant is made of). Disconnected, it stays chosen
     * and comes back on its own, like "verify with WhatsApp".
     */
    public static function whatsappAssistantEnabled(): bool
    {
        return self::whatsappAssistantChosen() && WhatsappInbound::canConverse();
    }

    /** What the admin picked, whether or not it can work right now. */
    public static function whatsappAssistantChosen(): bool
    {
        return (bool) self::get(self::WHATSAPP_ASSISTANT);
    }

    /**
     * Whether the assistant uses a WhatsApp form for this ('quiz' or
     * 'register') - the admin's choice. Whether the form is published is the
     * caller's question: until it is, the chat is used anyway.
     */
    public static function whatsappPrefersForm(string $what): bool
    {
        return self::get($what === 'quiz' ? self::WHATSAPP_QUIZ_STYLE : self::WHATSAPP_REGISTER_STYLE) !== 'chat';
    }

    /**
     * How phone numbers are proven at registration, login and reset - the
     * method in force. "Verify with WhatsApp" counts as off while there is no
     * number to message or no webhook secret (QuikPair disconnected, say):
     * that would hand families a link that cannot work. The admin's choice is
     * kept, and comes back on its own once WhatsApp is connected again.
     */
    public static function phoneVerificationMethod(): PhoneVerificationMethod
    {
        $chosen = self::chosenPhoneVerificationMethod();

        return $chosen === PhoneVerificationMethod::Whatsapp && ! WhatsappInbound::ready()
            ? PhoneVerificationMethod::Off
            : $chosen;
    }

    /** What the admin picked, whether or not it can work right now. */
    public static function chosenPhoneVerificationMethod(): PhoneVerificationMethod
    {
        return PhoneVerificationMethod::tryFrom((string) self::get(self::PHONE_VERIFICATION_METHOD))
            ?? PhoneVerificationMethod::Off;
    }

    /** XP between one level and the next, past the last level an admin has set up. */
    public static function levelEndlessStep(): int
    {
        return (int) self::get(self::LEVEL_ENDLESS_STEP);
    }

    /** The disk chosen for pictures. Read it through Services\Uploads\StorageDisks. */
    public static function storageDisk(): string
    {
        return (string) self::get(self::STORAGE_DISK);
    }

    /** The disk chosen for private files. Read it through Services\Uploads\StorageDisks. */
    public static function privateStorageDisk(): string
    {
        return (string) self::get(self::PRIVATE_STORAGE_DISK);
    }

    /** Whether uploaded pictures are scaled down and re-encoded before they are kept. */
    public static function compressImages(): bool
    {
        return (bool) self::get(self::COMPRESS_IMAGES);
    }

    /** 'webp', or 'keep' for the format it was uploaded in. */
    public static function imageFormat(): string
    {
        return (string) self::get(self::IMAGE_FORMAT);
    }

    public static function imageQuality(): int
    {
        return (int) self::get(self::IMAGE_QUALITY);
    }

    /** The longest side a kept picture may have, in pixels. */
    public static function imageMaxSide(): int
    {
        return (int) self::get(self::IMAGE_MAX_SIDE);
    }

    /** Whether uploads that are not photos (SVG artwork) are made smaller too. */
    public static function compressFiles(): bool
    {
        return (bool) self::get(self::COMPRESS_FILES);
    }

    /** Whether families are reminded of a daily quiz not done yet - SendDailyQuizReminders. */
    public static function dailyQuizReminderEnabled(): bool
    {
        return (bool) self::get(self::DAILY_QUIZ_REMINDER);
    }

    /** "19:00", India time. */
    public static function dailyQuizReminderTime(): string
    {
        return (string) self::get(self::DAILY_QUIZ_REMINDER_TIME);
    }

    /** @return array<string, string> {"ml": ..., "en": ...} */
    public static function dailyQuizReminderTitle(): array
    {
        return (array) self::get(self::DAILY_QUIZ_REMINDER_TITLE);
    }

    /** @return array<string, string> with `{names}` where the children's names go */
    public static function dailyQuizReminderBody(): array
    {
        return (array) self::get(self::DAILY_QUIZ_REMINDER_BODY);
    }

    /**
     * The app screens that cannot be screenshotted or recorded. Everything not
     * listed can be. An empty list is a real choice: nothing is blocked.
     *
     * @return list<AppScreen>
     */
    public static function screenshotBlockedScreens(): array
    {
        $blocked = (array) self::get(self::SCREENSHOT_BLOCKED_SCREENS);

        return array_values(array_filter(
            AppScreen::cases(),
            fn (AppScreen $screen): bool => in_array($screen->value, $blocked, true),
        ));
    }

    public static function get(string $key): mixed
    {
        $stored = self::all();

        return array_key_exists($key, $stored)
            ? $stored[$key]
            : config("quiz.settings.{$key}");
    }

    public static function set(string $key, mixed $value, ?int $userId = null): void
    {
        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value, 'updated_by' => $userId],
        );

        Cache::forget(self::CACHE_KEY);

        // Extra-child prices appear on the pre-rendered pricing cards.
        if ($key === self::EXTRA_STUDENTS_ENABLED) {
            SiteRebuild::request();
        }
    }

    /** Drop a setting, so it falls back to config/quiz.php again. */
    public static function forget(string $key): void
    {
        Setting::query()->where('key', $key)->delete();

        Cache::forget(self::CACHE_KEY);
    }

    /** @return array<string, mixed> */
    private static function all(): array
    {
        /** @var array<string, mixed> */
        return Cache::rememberForever(
            self::CACHE_KEY,
            fn (): array => Setting::query()->pluck('value', 'key')->all(),
        );
    }
}
