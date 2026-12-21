<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Models\Subscription;
use Illuminate\Support\Str;

/**
 * What the WhatsApp assistant says. Read by a parent or a child on a phone, so
 * the wording stays short, plain and warm - the brand guide at
 * ../schoolQuiz-Frontend/docs/design-system.md. WhatsApp formatting: *bold*.
 */
final class AssistantMessages
{
    public static function brand(): string
    {
        return (string) config('app.name');
    }

    /**
     * Names are stored in capitals ("AMMU"); in a chat that reads as shouting.
     */
    public static function name(string $name): string
    {
        return Str::title(Str::lower(trim($name)));
    }

    public static function greeting(string $name, ?Subscription $subscription, ?string $title): string
    {
        $lines = ['Hi '.self::name($name).'! 👋'];

        if ($title !== null) {
            $lines[] = '';
            $lines[] = "🏆 Congratulations - you're {$title}!";
        }

        if ($subscription === null || ! $subscription->isEntitled()) {
            $limit = (int) config('quiz.subscription.lapsed_daily_limit');
            $lines[] = '';
            $lines[] = $limit > 0
                ? "Your plan has ended. You can still answer {$limit} questions a day - subscribe for unlimited practice."
                : 'Your plan has ended. Subscribe to keep practising.';
        } elseif ($subscription->isTrialing()) {
            $lines[] = '';
            $lines[] = 'Your free trial ends on *'.self::date($subscription).'*.';
        }

        $lines[] = '';
        $lines[] = 'What would you like to do?';

        return implode("\n", $lines);
    }

    public static function notRegistered(): string
    {
        return implode("\n", [
            'Hi! 👋',
            '',
            "This number isn't registered with ".self::brand().' yet.',
            'Sign up in a minute and start practising for your LSS and USS exams.',
        ]);
    }

    public static function inactive(): string
    {
        return 'This account is not active. Please contact us if you think this is a mistake.';
    }

    public static function logIn(): string
    {
        return 'Tap below to open '.self::brand()." - you'll be signed in, no password needed.";
    }

    public static function resetPassword(): string
    {
        return "Tap below to choose a new password. You'll be signed in straight after.";
    }

    public static function certificate(string $name, string $title): string
    {
        return implode("\n", [
            '🏆 Congratulations, '.self::name($name).'!',
            '',
            "You're {$title}.",
            'Tap below to see your certificate - download it or share it with family.',
        ]);
    }

    public static function noCertificate(): string
    {
        return 'No certificate right now. Get into the top 10 of a leaderboard and one is waiting for you here! 💪';
    }

    public static function subscribe(?Subscription $subscription): string
    {
        $lead = $subscription?->isTrialing() === true
            ? 'Your free trial ends on *'.self::date($subscription).'*.'
            : 'Your plan has ended.';

        return implode("\n", [
            $lead,
            '',
            'Subscribe for unlimited questions every day, the leaderboards and certificates.',
            "Tap below - you'll be signed in and taken straight to the plans.",
        ]);
    }

    public static function alreadyPaid(Subscription $subscription): string
    {
        return "You're subscribed - your ".self::plan($subscription).' plan is active until *'.self::date($subscription).'*. Thank you! 💜';
    }

    public static function paymentReceived(Subscription $subscription): string
    {
        return implode("\n", [
            '✅ *Payment received - thank you!*',
            '',
            'Your '.self::plan($subscription).' plan is active until *'.self::date($subscription).'*.',
            'Enjoy unlimited practice on '.self::brand().'.',
            '',
            'Send "menu" any time.',
        ]);
    }

    public static function tooManyLinks(): string
    {
        return "You've asked for a lot of links. Please try again in a little while.";
    }

    public static function linkFooter(bool $reset = false): string
    {
        $minutes = max(1, (int) config($reset ? 'quiz.whatsapp_assistant.reset_link_minutes' : 'quiz.whatsapp_assistant.link_minutes'));

        return "Works once, for {$minutes} ".($minutes === 1 ? 'minute' : 'minutes');
    }

    /** Cut to WhatsApp's field limits without splitting a character. */
    public static function limit(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : rtrim(mb_substr($text, 0, $max - 1)).'…';
    }

    private static function date(Subscription $subscription): string
    {
        return $subscription->ends_at->format('j F Y');
    }

    private static function plan(Subscription $subscription): string
    {
        return (string) ($subscription->plan?->translate('name', 'en') ?? self::brand());
    }
}
