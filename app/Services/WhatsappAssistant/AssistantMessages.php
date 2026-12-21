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

    public static function greeting(string $name, ?Subscription $subscription, ?string $title, bool $welcome = false): string
    {
        $lines = $welcome
            ? [self::welcome(), '', 'Hi '.self::name($name).'! 👋']
            : ['Hi '.self::name($name).'! 👋'];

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
            'Hi! 👋 Welcome to '.self::brand().'.',
            '',
            "This number isn't registered with us yet.",
            'Try 5 questions free, or sign up in a minute and start practising for your LSS and USS exams.',
        ]);
    }

    public static function demoChooseGrade(): string
    {
        return "Let's try 5 questions! 🎯\n\nWhich class is your child in?";
    }

    public static function demoChooseMedium(): string
    {
        return 'Malayalam or English?';
    }

    /** @param  list<string>  $options  "*A)* …" lines */
    public static function demoQuestion(int $number, int $of, string $body, array $options): string
    {
        return self::limit(implode("\n", ["*Question {$number} of {$of}*", '', $body, '', ...$options]), 4096);
    }

    public static function demoResult(bool $right, ?string $answer, ?string $explanation, int $points = 0): string
    {
        $lines = [$right ? '✅ *Right!*'.($points > 0 ? " +{$points} points" : '') : '❌ *Not quite.*'];

        if (! $right && $answer !== null) {
            $lines[] = "The answer is {$answer}";
        }

        if (filled($explanation)) {
            $lines[] = '';
            $lines[] = (string) $explanation;
        }

        return self::limit(implode("\n", $lines), 4096);
    }

    public static function demoSummary(int $right, int $of): string
    {
        $cheer = match (true) {
            $right === $of => 'Perfect score! 🌟',
            $right * 2 >= $of => 'Well done! 👏',
            default => 'Good try! 💪',
        };
        $days = (int) config('quiz.subscription.trial_days');

        return implode("\n", [
            "*You got {$right} of {$of} right.* {$cheer}",
            '',
            'Register to keep practising - questions for your class every day, points, leaderboards and certificates.'
                .($days > 0 ? " The first {$days} days are free." : ''),
        ]);
    }

    /** A child's set of questions is over. */
    public static function quizSummary(int $right, int $of, int $points, ?int $freeLeft): string
    {
        $cheer = match (true) {
            $of > 0 && $right === $of => 'Perfect! 🌟',
            $right * 2 >= $of => 'Well done! 👏',
            default => 'Keep going! 💪',
        };

        $lines = ["*{$right} of {$of} right* - {$points} points. {$cheer}"];

        if ($freeLeft === 0) {
            $lines[] = '';
            $lines[] = self::quizFreeUsed();
        } elseif ($freeLeft !== null) {
            $lines[] = '';
            $lines[] = "{$freeLeft} free ".($freeLeft === 1 ? 'question' : 'questions').' left today.';
        }

        return implode("\n", $lines);
    }

    public static function quizFreeUsed(): string
    {
        return "That's today's free questions. Subscribe for unlimited questions every day - or come back tomorrow!";
    }

    public static function quizNone(): string
    {
        return "You've answered everything we have for now - well done! New questions arrive often; check back soon.";
    }

    public static function quizForm(): string
    {
        return 'Tap below to answer '.QuizQuestions::setSize().' questions.';
    }

    public static function demoForm(): string
    {
        return 'Try '.QuizQuestions::setSize().' questions free - choose your class and start.';
    }

    public static function noChild(): string
    {
        return 'Add your child in the app first, then come back for questions.';
    }

    // Registration in the chat, one question at a time.

    public static function askParentName(): string
    {
        return "Let's sign you up - it takes a minute. ✍️\n\nWhat is the *parent's name*? (in English letters)\n\nSend \"cancel\" any time to stop.";
    }

    public static function askChildName(): string
    {
        return "What is your *child's name*? It's printed on certificates - in English letters.";
    }

    public static function askGender(): string
    {
        return 'Your child is…';
    }

    public static function askGrade(): string
    {
        return 'Which *class* is your child in?';
    }

    public static function askMedium(): string
    {
        return 'Which *medium* does your child study in?';
    }

    public static function askDistrict(): string
    {
        return 'Which *district* is the school in?';
    }

    public static function askSubDistrict(): string
    {
        return 'Which *sub-district*?';
    }

    public static function askSchoolSearch(): string
    {
        return "Type a part of your *school's name* - for example \"Kottooli\".";
    }

    public static function askSchoolPick(int $found): string
    {
        return $found > 0 ? 'Choose your school:' : "We couldn't find that school. Try another word, or choose \"Not listed\".";
    }

    public static function askSchoolName(): string
    {
        return "Type your *school's full name* (in English letters).";
    }

    public static function registeredInChat(): string
    {
        return "🎉 *Your account is ready!*\n\nYou log in with this WhatsApp number. Choose a password with the button below - or use \"Open the app\" from the menu any time, no password needed.";
    }

    public static function registrationCancelled(): string
    {
        return 'Sign-up stopped. Send "hi" whenever you want to start again.';
    }

    public static function demoEmpty(): string
    {
        return "We don't have questions ready for that class yet. Register and we'll have them waiting for you!";
    }

    public static function demoLimit(): string
    {
        return "That's all the free tries for today. Register to keep practising - it only takes a minute!";
    }

    public static function registerForm(): string
    {
        return 'Sign up in a minute - right here in WhatsApp. 👇';
    }

    public static function alreadyRegistered(): string
    {
        return 'This number already has an account. Send "menu" to see what you can do.';
    }

    public static function formExpired(): string
    {
        return 'This form has expired. Send "hi" to us on WhatsApp for a new one.';
    }

    public static function welcome(): string
    {
        $days = (int) config('quiz.subscription.trial_days');

        return '🎉 *Welcome to '.self::brand().'!*'.($days > 0 ? " Your {$days}-day free trial has started." : '');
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
