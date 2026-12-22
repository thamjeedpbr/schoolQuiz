<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\PhoneVerificationMethod;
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

    public const WHATSAPP_ASSISTANT = 'whatsapp_assistant';

    public const WHATSAPP_QUIZ_STYLE = 'whatsapp_quiz_style';

    public const WHATSAPP_REGISTER_STYLE = 'whatsapp_register_style';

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
        // A capped account has no room for an extra child, so none may be sold.
        return config('quiz.subscription.max_students') === null
            && (bool) self::get(self::EXTRA_STUDENTS_ENABLED);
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
