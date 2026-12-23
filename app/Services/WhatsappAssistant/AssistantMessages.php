<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Models\Grade;
use App\Models\PendingRegistration;
use App\Models\Plan;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonInterface;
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
                : "Without a plan, today's *Daily Quiz* is free - subscribe for unlimited practice.";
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

    /** @param  list<string>  $options */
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
        $days = Plan::trialLength();

        return implode("\n", [
            "*You got {$right} of {$of} right.* {$cheer}",
            '',
            'Register to keep practising - questions for your class every day, points, leaderboards and certificates.'
                .($days > 0 ? " The first {$days} days are free." : ''),
        ]);
    }

    /** A child's set of questions is over. */
    /**
     * "Question 2 - ❌ Wrong", "Question 1 - ✅ Correct +10".
     *
     * @param  array{n: int, correct: bool, points: int}  $item
     */
    public static function reviewHead(array $item): string
    {
        return "Question {$item['n']} - ".($item['correct']
            ? '✅ Correct'.($item['points'] > 0 ? " +{$item['points']}" : '')
            : '❌ Wrong');
    }

    /**
     * Under your answer: that it was the correct one, or what was.
     *
     * @param  array{correct: bool, answer: string|null}  $item
     */
    public static function reviewAnswer(array $item): string
    {
        if ($item['correct']) {
            return '✅ That is the correct answer.';
        }

        return self::labelled('Correct answer', $item['answer'] ?? '-');
    }

    /**
     * "Your answer: B) 56" - or, for an option too long for one line, the
     * label on its own line and the whole option under it.
     */
    public static function labelled(string $label, string $option): string
    {
        return mb_strlen($option) > 24 ? "{$label}:\n{$option}" : "{$label}: {$option}";
    }

    /**
     * The whole set, question by question, for the chat: number and result,
     * the question, your answer, the correct answer.
     *
     * @param  list<array{n: int, question: string, yours: string, answer: string|null, correct: bool, points: int}>  $review
     */
    public static function review(array $review): string
    {
        $blocks = array_map(fn (array $item): string => implode("\n", [
            '*'.self::reviewHead($item).'*',
            $item['question'],
            self::labelled('Your answer', $item['yours']),
            self::reviewAnswer($item),
        ]), $review);

        return self::limit(implode("\n\n", ['*Your answers*', ...$blocks]), 4096);
    }

    /** "*4 of 5 right* - 80 points. Well done! 👏" */
    public static function quizScore(int $right, int $of, int $points): string
    {
        $cheer = match (true) {
            $of > 0 && $right === $of => 'Perfect! 🌟',
            $right * 2 >= $of => 'Well done! 👏',
            default => 'Keep going! 💪',
        };

        return "*{$right} of {$of} right* - {$points} points. {$cheer}";
    }

    /** The score, and how many questions are left today when they are counted. */
    public static function quizSummary(string $score, ?int $freeLeft, bool $daily = false): string
    {
        if ($freeLeft === null) {
            return $score;
        }

        $questions = $freeLeft === 1 ? 'question' : 'questions';

        return $score."\n\n".($daily
            ? "{$freeLeft} {$questions} left in today's Daily Quiz."
            : "{$freeLeft} free {$questions} left today.");
    }

    /**
     * Nothing left of today's daily quiz here: done, and how long until the
     * next one. WhatsApp cannot tick a clock, so the time left is worked out
     * when the message is sent - asking again gives a fresh figure.
     *
     * @param  array{here: int, left: int, next_at: CarbonInterface}|null  $status  QuizQuestions::dailyStatus()
     */
    public static function dailyDone(?array $status, bool $paid): string
    {
        $lines = match (true) {
            $status === null => ["There's no Daily Quiz for your class today. Check back tomorrow!"],
            // Pictures and typed answers: WhatsApp cannot ask them.
            $status['left'] > 0 => [
                $status['left'] === 1
                    ? "One question of today's *Daily Quiz* is waiting in the app - it can't be answered here."
                    : "{$status['left']} questions of today's *Daily Quiz* are waiting in the app - they can't be answered here.",
                '⏳ The next quiz opens in *'.self::timeLeft($status['next_at']).'*, at 12 midnight.',
            ],
            default => [
                "✅ Today's *Daily Quiz* is done - it's once a day.",
                '⏳ The next one opens in *'.self::timeLeft($status['next_at']).'*, at 12 midnight.',
            ],
        };

        $lines[] = '';
        $lines[] = ($status['left'] ?? 0) > 0
            ? 'Tap below to finish it - your answers here are already counted.'
            : ($paid
            ? 'Want more? Tap below to keep practising.'
            : "Don't want to wait? Subscribe for unlimited questions - tap below, you'll be signed in and taken straight to the plans.");

        return implode("\n", $lines);
    }

    /**
     * The menu's line under "Daily Quiz", within a row's 72 characters.
     *
     * @param  array{here: int, left: int, next_at: CarbonInterface}|null  $status
     */
    public static function dailyRow(?array $status): string
    {
        return match (true) {
            $status === null => 'No quiz for your class today',
            $status['here'] > 0 => $status['here'].($status['here'] === 1 ? ' question' : ' questions').' left today - double points',
            $status['left'] > 0 => $status['left'].' left today, in the app',
            default => 'Done today - next in '.self::timeLeft($status['next_at']),
        };
    }

    /** "5 hours 20 minutes" - rounded up, so it never says zero. */
    public static function timeLeft(CarbonInterface $until): string
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($until, false) / 60));
        $hours = intdiv($minutes, 60);
        $minutes %= 60;

        return implode(' ', array_filter([
            $hours > 0 ? $hours.($hours === 1 ? ' hour' : ' hours') : null,
            $minutes > 0 ? $minutes.($minutes === 1 ? ' minute' : ' minutes') : null,
        ]));
    }

    public static function dailyForm(int $questions): string
    {
        return "📅 Today's *Daily Quiz*: {$questions} ".($questions === 1 ? 'question' : 'questions').', one try each, double points. Tap below to start.';
    }

    public static function quizFreeUsed(): string
    {
        return "That's today's free questions. Subscribe for unlimited questions every day - tap below, you'll be signed in and taken straight to the plans. Or come back tomorrow!";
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
        return 'Try '.QuizQuestions::setSize().' questions free - tap below to start.';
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

    public static function askCategory(): string
    {
        return 'Which *exam* is your child preparing for?';
    }

    public static function askGrade(): string
    {
        return 'Which *class* is your child in?';
    }

    public static function askDob(): string
    {
        return "Your child's *date of birth*? Type it like 14-06-2016, or tap Skip.";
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

    /** Signed up on WhatsApp itself: no password was chosen, so how to log in later. */
    public static function registered(User $user): string
    {
        return self::accountCreated($user).' Next time, choose *Log in with WhatsApp* there.';
    }

    /** The menu under the Open app button, for a family staying in the chat. */
    public static function carryOnHere(): string
    {
        return "Or carry on right here in WhatsApp. 👇 It's the same account - your points and today's *Daily Quiz* are shared with the app.";
    }

    /**
     * A sign-up saved on the website or app for this number. The names and class
     * are enough to recognise it; the school is left out, because a mistyped
     * number would show it to somebody else.
     */
    public static function signUpSaved(PendingRegistration $pending): string
    {
        $details = $pending->formDetails() ?? [];
        $class = Grade::query()->whereKey($details['grade_id'] ?? null)->value('number');

        return implode("\n", [
            'Welcome back! 👋 We kept your sign-up:',
            '',
            'Parent: *'.self::name((string) ($details['name'] ?? '')).'*',
            'Student: *'.self::name((string) ($details['student_name'] ?? '')).'*'.($class === null ? '' : " (Class {$class})"),
            '',
            'Is this you? Tap *Create account* - nothing to type again.',
        ]);
    }

    public static function signUpUnfinished(): string
    {
        return "Welcome back! 👋 You're part-way through signing up. Carry on where you stopped, or start again?";
    }

    public static function registrationCancelled(): string
    {
        return 'Sign-up stopped. Tap below whenever you want to start again.';
    }

    public static function demoEmpty(): string
    {
        return "We don't have questions ready for that class yet. Register and we'll have them waiting for you!";
    }

    public static function demoLimit(): string
    {
        return "That's today's free questions. Register to keep practising - it only takes a minute!";
    }

    public static function registerForm(): string
    {
        return 'Sign up in a minute - right here in WhatsApp. 👇';
    }

    public static function alreadyRegistered(): string
    {
        return 'This number already has an account - tap Menu to see what you can do.';
    }

    public static function formExpired(): string
    {
        return 'This form has expired. Close it - the chat has buttons to carry on.';
    }

    public static function formExpiredChat(): string
    {
        return 'That form had expired - here is where to carry on. 👇';
    }

    /** The sign-up on the website or app is finished; the Open app button is under this. */
    public static function accountCreated(User $user): string
    {
        $student = $user->defaultStudent();
        $days = Plan::trialLength();

        return implode("\n", [
            '🎉 *Welcome to '.self::brand().', '.self::name((string) $user->name).'!*',
            '',
            ($student === null ? 'Your account' : self::name((string) $student->name)."'s account").' is ready.'
                .($days > 0 ? " Your {$days}-day free trial has started." : ''),
            '',
            'Tap *Open app* below to start - you will be signed in, no password needed.',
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
            "You're {$title}. 🎉",
        ]);
    }

    public static function certificateNext(): string
    {
        return 'Save your certificate, or forward it to family - then keep practising for the next one! Tap *Menu* below. 👇';
    }

    public static function noCertificate(): string
    {
        return 'No certificate right now. Get into the top 10 of a leaderboard and one is waiting for you here! 💪';
    }

    public static function subscribe(?Subscription $subscription, ?Student $student = null): string
    {
        $who = $student === null ? 'Your' : self::name((string) $student->name)."'s";
        $category = $student === null ? '' : self::categorySuffix($student);

        $lead = $subscription?->isTrialing() === true
            ? "{$who} free trial{$category} ends on *".self::date($subscription).'*.'
            : "{$who} plan{$category} has ended.";

        return implode("\n", [
            $lead,
            '',
            'Subscribe for unlimited questions every day, the leaderboards and certificates.'
                .($student === null ? '' : ' Each child has their own plan.'),
            "Tap below - you'll be signed in and taken straight to the plans.",
        ]);
    }

    /** " (LSS)", or nothing for a child whose class is in no exam category. */
    public static function categorySuffix(Student $student): string
    {
        $code = $student->examCategory?->code;

        return $code === null ? '' : " ({$code})";
    }

    /** One line on a child's plan, for the "Switch child" list. */
    public static function childPlan(Student $student, ?Subscription $subscription): string
    {
        $category = $student->examCategory?->code;
        $plan = match (true) {
            $subscription === null || ! $subscription->isEntitled() => 'No plan - Daily Quiz only',
            $subscription->isTrialing() => 'Free trial until '.self::date($subscription),
            default => self::plan($subscription).' until '.self::date($subscription),
        };

        return $category === null ? $plan : "{$category} · {$plan}";
    }

    public static function chooseChild(): string
    {
        return "Who's playing? Each child has their own plan - choose one and the questions, certificate and plan here will be theirs.";
    }

    public static function switched(Student $student, ?Subscription $subscription): string
    {
        return implode("\n", [
            'Now playing as *'.self::name((string) $student->name).'*'.self::categorySuffix($student).'.',
            self::childPlan($student, $subscription).'.',
            '',
            'What would you like to do?',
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
            'Tap *Menu* below for questions, your certificate and more.',
        ]);
    }

    public static function tooManyLinks(): string
    {
        return "You've asked for a lot of links. Please try again in a little while - everything else is in the menu.";
    }

    public static function linkFooter(bool $reset = false): string
    {
        $minutes = max(1, (int) config($reset ? 'quiz.whatsapp_assistant.reset_link_minutes' : 'quiz.whatsapp_assistant.link_minutes'));

        [$count, $unit] = $minutes % 60 === 0 ? [intdiv($minutes, 60), 'hour'] : [$minutes, 'minute'];

        return "Works once, for {$count} ".Str::plural($unit, $count);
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
