<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Actions\FindTopperTitles;
use App\Actions\IssueWhatsappSignInLink;
use App\Enums\Feature;
use App\Facades\WhatsApp;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;
use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Support\AppSettings;
use App\Support\CurrentSubscription;
use App\Support\Sanitizer;
use App\Support\TopperTitleText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Answers families who message our WhatsApp number - docs/whatsapp-assistant.md.
 *
 * Who is asking is the number the signed webhook says the message came FROM, and
 * nothing else; every link it sends signs in that number's own account, and goes
 * only to that number. Everything a family can do here they can already do in the
 * app - this is a shortcut to it, never a second set of rules.
 */
final class WhatsappAssistant
{
    /** The ids our buttons and list rows carry back when tapped. */
    public const MENU = 'menu';

    public const CERTIFICATE = 'certificate';

    public const SUBSCRIBE = 'subscribe';

    public const LOG_IN = 'login';

    public const RESET = 'reset';

    public function __construct(
        private readonly FindTopperTitles $titles,
        private readonly IssueWhatsappSignInLink $links,
    ) {}

    /**
     * One message from a family.
     *
     * @param  string|null  $choice  the id of the button or list row tapped; null for typed text
     */
    public function handle(string $waId, ?string $messageId, ?string $choice): void
    {
        if (! AppSettings::whatsappAssistantEnabled()) {
            return;
        }

        // QuikPair retries, and its panel can resend: one answer per message.
        if (filled($messageId) && ! Cache::add('wa-assistant:message:'.$messageId, true, now()->addDay())) {
            return;
        }

        $phone = Sanitizer::phone($waId);

        if ($phone === null || $phone === '') {
            return;
        }

        $user = User::query()->where('phone', $phone)->first();

        WhatsappChat::query()->updateOrCreate(
            ['phone' => $phone],
            ['wa_id' => $waId, 'user_id' => $user?->id, 'last_inbound_at' => now()],
        );

        // Two bots answering each other would otherwise never stop.
        $key = 'wa-assistant:replies:'.$phone;

        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('quiz.whatsapp_assistant.replies_per_hour')))) {
            return;
        }

        RateLimiter::hit($key, 3600);

        try {
            $this->answer($waId, $user, $choice);
        } catch (WhatsAppException $e) {
            // Nothing to tell the family through a channel that just failed.
            Log::warning('WhatsApp assistant could not reply.', ['code' => $e->getMessage()]);
        }
    }

    /**
     * "Payment received" after a family pays - plain text, so only while the
     * 24-hour window their own last message opened is still open.
     */
    public function paymentReceived(Subscription $subscription): void
    {
        if (! AppSettings::whatsappAssistantEnabled()) {
            return;
        }

        $user = $subscription->account()->first();
        $chat = $user?->phone === null ? null : WhatsappChat::query()->where('phone', $user->phone)->first();

        if ($chat === null || ! $chat->windowOpen()) {
            return;
        }

        try {
            $this->sender()->sendText($chat->wa_id, AssistantMessages::paymentReceived($subscription));
        } catch (WhatsAppException $e) {
            Log::warning('WhatsApp assistant could not confirm a payment.', ['code' => $e->getMessage()]);
        }
    }

    private function answer(string $to, ?User $user, ?string $choice): void
    {
        if ($user === null) {
            $this->sender()->sendLink($to, AssistantMessages::notRegistered(), 'Register', $this->site('/auth/register'));

            return;
        }

        if (! $user->status->canLogIn()) {
            $this->sender()->sendText($to, AssistantMessages::inactive());

            return;
        }

        $student = $user->defaultStudent();
        $subscription = CurrentSubscription::forAccount($user);

        match ($choice) {
            self::CERTIFICATE => $this->certificate($to, $user, $student),
            self::SUBSCRIBE => $this->subscribe($to, $user, $subscription),
            self::LOG_IN => $this->withLink($to, fn (): string => $this->links->signIn($user), AssistantMessages::logIn(), 'Open '.AssistantMessages::brand()),
            self::RESET => $this->withLink($to, fn (): string => $this->links->resetPassword($user), AssistantMessages::resetPassword(), 'Reset password', reset: true),
            default => $this->menu($to, $user, $student, $subscription),
        };
    }

    private function menu(string $to, User $user, ?Student $student, ?Subscription $subscription): void
    {
        $rows = [];
        $title = $this->bestTitle($user, $student);

        if ($title !== null) {
            $rows[] = ['id' => self::CERTIFICATE, 'title' => '🏆 My certificate', 'description' => AssistantMessages::limit(ucfirst($title), 72)];
        }

        if (! $this->isPaid($subscription)) {
            $rows[] = ['id' => self::SUBSCRIBE, 'title' => '⭐ Subscribe', 'description' => 'Unlimited questions, every day'];
        }

        $rows[] = ['id' => self::LOG_IN, 'title' => '📱 Open '.AssistantMessages::brand(), 'description' => 'Signed in, no password needed'];
        $rows[] = ['id' => self::RESET, 'title' => '🔑 Reset password', 'description' => 'Choose a new password'];

        $this->sender()->sendList(
            $to,
            AssistantMessages::greeting($student->name ?? $user->name, $subscription, $title),
            [['title' => 'Menu', 'rows' => $rows]],
            ['button' => 'Menu', 'footer' => 'Send "menu" any time'],
        );
    }

    private function certificate(string $to, User $user, ?Student $student): void
    {
        $title = $this->bestTitle($user, $student);

        if ($title === null) {
            $this->sender()->sendText($to, AssistantMessages::noCertificate());

            return;
        }

        $this->withLink(
            $to,
            fn (): string => $this->links->signIn($user, '/app?certificate=1'),
            AssistantMessages::certificate($student->name ?? $user->name, $title),
            'Get certificate',
        );
    }

    private function subscribe(string $to, User $user, ?Subscription $subscription): void
    {
        if ($subscription !== null && $this->isPaid($subscription)) {
            $this->sender()->sendText($to, AssistantMessages::alreadyPaid($subscription));

            return;
        }

        $this->withLink(
            $to,
            fn (): string => $this->links->signIn($user, '/app/subscription'),
            AssistantMessages::subscribe($subscription),
            'Subscribe',
        );
    }

    /**
     * A sign-in link behind a button - within the per-number allowance of links,
     * because each one is a way in without a password.
     *
     * @param  callable(): string  $url
     */
    private function withLink(string $to, callable $url, string $body, string $label, bool $reset = false): void
    {
        $key = 'wa-assistant:links:'.Sanitizer::phone($to);

        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('quiz.whatsapp_assistant.links_per_hour')))) {
            $this->sender()->sendText($to, AssistantMessages::tooManyLinks());

            return;
        }

        RateLimiter::hit($key, 3600);

        $this->sender()->sendLink($to, $body, $label, $url(), ['footer' => AssistantMessages::linkFooter($reset)]);
    }

    /**
     * The child's best title in words, or null: only while certificates are
     * switched on and the plan includes leaderboards - the same two gates the
     * app's home screen has.
     */
    private function bestTitle(User $user, ?Student $student): ?string
    {
        if ($student === null
            || ! AppSettings::certificatesEnabled()
            || ! CurrentSubscription::allows($user, Feature::Leaderboards)) {
            return null;
        }

        $best = ($this->titles)($student)[0] ?? null;

        return $best === null ? null : TopperTitleText::inSentence($best);
    }

    /** On a plan they paid for - not a trial, not lapsed. */
    private function isPaid(?Subscription $subscription): bool
    {
        return $subscription !== null && $subscription->isEntitled() && ! $subscription->isTrialing();
    }

    private function site(string $path): string
    {
        return config('quiz.whatsapp_assistant.site_url').$path;
    }

    private function sender(): QuikpairWhatsappService
    {
        /** @var QuikpairWhatsappService */
        return WhatsApp::driver('quikpair');
    }
}
