<?php

declare(strict_types=1);

namespace App\Services\WhatsappAssistant;

use App\Actions\FindTopperTitles;
use App\Actions\IssueWhatsappSignInLink;
use App\Actions\SendPhoneVerifiedReply;
use App\Enums\Feature;
use App\Facades\WhatsApp;
use App\Http\Controllers\Whatsapp\CertificateController;
use App\Models\PendingRegistration;
use App\Models\QuikpairConnection;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WhatsappChat;
use App\Models\WhatsappFlowSession;
use App\Services\Certificates\CertificateImage;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;
use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Support\AppSettings;
use App\Support\CurrentSubscription;
use App\Support\Sanitizer;
use App\Support\TopperTitleText;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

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

    public const REGISTER = 'register';

    /** "Switch child": lists the account's children. A row carries `switch:{id}`. */
    public const SWITCH = 'switch';

    public function __construct(
        private readonly FindTopperTitles $titles,
        private readonly IssueWhatsappSignInLink $links,
        private readonly RegistrationForm $registration,
        private readonly QuizForm $quizForm,
        private readonly QuizQuestions $questions,
    ) {}

    /**
     * One message from a family.
     *
     * @param  string|null  $choice  the id of the button or list row tapped; null for typed text
     * @param  string|null  $text  what was typed, for a text message
     */
    public function handle(string $waId, ?string $messageId, ?string $choice, ?string $text = null): void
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

        $chat = WhatsappChat::query()->updateOrCreate(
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
            $this->answer($chat, $user, $choice, $text);
        } catch (WhatsAppException $e) {
            // Nothing to tell the family through a channel that just failed.
            Log::warning('WhatsApp assistant could not reply.', ['code' => $e->getMessage()]);
        }
    }

    /**
     * "Payment received" after a family pays, with a Menu button - a free-form
     * message, so only while the 24-hour window their own last message opened
     * is still open.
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

        // The child the payment was for, so the menu that follows is theirs.
        $student = $subscription->student()->with(['grade', 'school', 'examCategory'])->first();

        if ($student !== null) {
            $chat->forceFill(['student_id' => $student->id])->save();
        }

        try {
            $this->menu($chat->wa_id, $user, $student ?? $user->defaultStudent(), $subscription, body: AssistantMessages::paymentReceived($subscription));
        } catch (WhatsAppException $e) {
            Log::warning('WhatsApp assistant could not confirm a payment.', ['code' => $e->getMessage()]);
        }
    }

    /**
     * A form opened after it expired or was used: inside a form there is no
     * button to offer, so the chat gets the way on instead - the menu, or Try
     * questions / Register for a number with no account. Once per form, and
     * only within the 24-hour window.
     */
    public function formClosed(string $token): void
    {
        $hash = hash('sha256', $token);
        $session = $token === '' ? null : WhatsappFlowSession::query()->where('token_hash', $hash)->first();
        $chat = $session === null ? null : WhatsappChat::query()->where('phone', $session->phone)->first();

        if ($chat === null || ! AppSettings::whatsappAssistantEnabled() || ! $chat->windowOpen()
            || ! Cache::add('wa-assistant:form-closed:'.$hash, true, now()->addDay())) {
            return;
        }

        $user = User::query()->where('phone', $chat->phone)->first();

        try {
            if ($user === null) {
                $this->sender()->sendButtons($chat->wa_id, AssistantMessages::formExpiredChat(), [
                    ['id' => Demo::START, 'title' => '🎯 Try '.QuizQuestions::setSize().' questions'],
                    ['id' => self::REGISTER, 'title' => '✍️ Register'],
                ]);
            } elseif ($user->status->canLogIn()) {
                $student = $chat->studentFor($user);
                $this->menu($chat->wa_id, $user, $student, $this->subscriptionOf($student));
            }
        } catch (WhatsAppException $e) {
            Log::warning('WhatsApp assistant could not follow up a closed form.', ['code' => $e->getMessage()]);
        }
    }

    /**
     * The certificate's link for WhatsApp to fetch: always https, on the host
     * this request came to, with only the path and query signed.
     *
     * Signing the whole URL broke behind the hosting's proxy: PHP saw the
     * webhook as http, so the link was signed for http://, WhatsApp's fetch was
     * redirected to https:// and the signature no longer matched (403, and no
     * picture). The route checks the relative signature (`signed:relative`).
     */
    public static function certificateUrl(Student $student): string
    {
        $path = URL::temporarySignedRoute('whatsapp.certificate', now()->addMinutes(15), ['student' => $student], absolute: false);
        $host = app()->runningInConsole() ? (string) parse_url((string) config('app.url'), PHP_URL_HOST) : request()->getHost();

        return 'https://'.$host.$path;
    }

    /**
     * The Menu button every message that would otherwise end the conversation
     * carries - so a family always has something to tap.
     *
     * @return list<array{id: string, title: string}>
     */
    public static function menuButton(): array
    {
        return [['id' => self::MENU, 'title' => '☰ Menu']];
    }

    /**
     * Buttons to a number, from a form's endpoint after the response - a set's
     * summary with what to do next.
     *
     * @param  list<array{id: string, title: string}>  $buttons
     */
    public function sendButtons(string $to, string $body, array $buttons): void
    {
        try {
            $this->sender()->sendButtons($to, $body, $buttons);
        } catch (WhatsAppException $e) {
            Log::warning('WhatsApp assistant could not send a summary.', ['code' => $e->getMessage()]);
        }
    }

    /**
     * Send something through QuikPair from outside a conversation turn (a
     * form's endpoint, after its response), never letting a failed send
     * break the caller.
     *
     * @param  callable(QuikpairWhatsappService): mixed  $send
     */
    public function send(callable $send): void
    {
        try {
            $send($this->sender());
        } catch (WhatsAppException $e) {
            Log::warning('WhatsApp assistant could not send.', ['code' => $e->getMessage()]);
        }
    }

    /**
     * Today's free questions are spent: the plans, behind a button that signs
     * the family in and opens the subscription page - the one thing on offer
     * until tomorrow. $body is the set's summary when one just ended.
     */
    public function outOfFree(string $to, User $user, ?string $body = null, ?Student $student = null): void
    {
        $this->withLink(
            $to,
            $user,
            fn (): string => $this->links->signIn($user, self::plansPath($student)),
            $body ?? AssistantMessages::quizFreeUsed(),
            '⭐ Subscribe',
        );
    }

    /**
     * Nothing left to answer here today. The daily quiz is done: when the next
     * one opens, then more questions for a paid child or the plans for anyone
     * else. Free feed questions spent: the plans. $score is the set's score when
     * one just ended.
     */
    public function nothingLeft(string $to, User $user, Student $student, bool $daily, ?string $score = null): void
    {
        $body = ($score === null ? '' : $score."\n\n").self::nothingLeftText($student, $daily);

        // The rest of today's set is waiting in the app: straight to it.
        if (($daily || QuizQuestions::dailyOnly($student)) && (QuizQuestions::dailyStatus($student)['left'] ?? 0) > 0) {
            // The link signs in as the account's default child, whose daily quiz
            // is not this one's.
            $path = $user->defaultStudent()?->id === $student->id ? '/app/play?daily=1' : '/app';
            $this->withLink($to, $user, fn (): string => $this->links->signIn($user, $path), $body, 'Finish in the app');

            return;
        }

        if ($daily && ! QuizQuestions::dailyOnly($student)) {
            $this->sender()->sendButtons($to, $body, [
                ['id' => ChatQuiz::START, 'title' => '📝 Answer questions'],
                ...self::menuButton(),
            ]);

            return;
        }

        $this->outOfFree($to, $user, $body, $student);
    }

    public static function nothingLeftText(Student $student, bool $daily): string
    {
        return $daily || QuizQuestions::dailyOnly($student)
            ? AssistantMessages::dailyDone(QuizQuestions::dailyStatus($student), ! QuizQuestions::dailyOnly($student))
            : AssistantMessages::quizFreeUsed();
    }

    /**
     * Just registered through the WhatsApp form or the chat: welcome with an
     * Open app button, then the menu to carry on here instead.
     */
    public function welcome(User $user): void
    {
        $chat = $user->phone === null ? null : WhatsappChat::query()->where('phone', $user->phone)->first();

        if ($chat === null || ! AppSettings::whatsappAssistantEnabled()) {
            return;
        }

        $chat->forceFill(['user_id' => $user->id, 'state' => null])->save();

        try {
            $this->sender()->sendLink(
                $chat->wa_id,
                AssistantMessages::registered($user),
                SendPhoneVerifiedReply::LABEL,
                $this->links->signIn($user),
                ['footer' => AssistantMessages::linkFooter()],
            );
            $this->offerChat($chat, $user);
        } catch (WhatsAppException $e) {
            Log::warning('WhatsApp assistant could not welcome a new account.', ['code' => $e->getMessage()]);
        }
    }

    /**
     * A sign-up from the website or app just finished with the message from
     * $waId. SendPhoneVerifiedReply has sent the Open app button; this is the
     * menu under it, for a family that would rather stay in the chat.
     */
    public function carryOnHere(string $waId, User $user): void
    {
        if ($user->phone === null || ! AppSettings::whatsappAssistantEnabled()) {
            return;
        }

        $chat = WhatsappChat::query()->updateOrCreate(
            ['phone' => $user->phone],
            ['wa_id' => $waId, 'user_id' => $user->id, 'last_inbound_at' => now(), 'state' => null],
        );

        $this->send(fn () => $this->offerChat($chat, $user));
    }

    private function offerChat(WhatsappChat $chat, User $user): void
    {
        $student = $chat->studentFor($user);
        $this->menu($chat->wa_id, $user, $student, $this->subscriptionOf($student), body: AssistantMessages::carryOnHere());
    }

    private function answer(WhatsappChat $chat, ?User $user, ?string $choice, ?string $text): void
    {
        $to = $chat->wa_id;

        if ($user === null) {
            $this->stranger($chat, $choice, $text);

            return;
        }

        // Nothing here can help a blocked account; nothing to offer but this.
        if (! $user->status->canLogIn()) {
            $this->sender()->sendText($to, AssistantMessages::inactive());

            return;
        }

        if ($choice !== null && str_starts_with($choice, self::SWITCH.':')) {
            $this->switchTo($chat, $user, (int) substr($choice, strlen(self::SWITCH) + 1));

            return;
        }

        $student = $chat->studentFor($user);
        $subscription = $this->subscriptionOf($student);

        if (ChatQuiz::owns($choice)) {
            $this->questions($chat, $user, $student, (string) $choice);

            return;
        }

        match ($choice) {
            self::CERTIFICATE => $this->certificate($to, $user, $student),
            self::SUBSCRIBE => $this->subscribe($to, $user, $student, $subscription),
            self::SWITCH => $this->children($to, $user, $student),
            self::LOG_IN => $this->withLink($to, $user, fn (): string => $this->links->signIn($user), AssistantMessages::logIn(), 'Open '.AssistantMessages::brand()),
            self::RESET => $this->withLink($to, $user, fn (): string => $this->links->resetPassword($user), AssistantMessages::resetPassword(), 'Reset password', reset: true),
            default => $this->menu($to, $user, $student, $subscription),
        };
    }

    /**
     * A number with no account: the demo, signing up, or the two buttons that
     * offer them.
     */
    private function stranger(WhatsappChat $chat, ?string $choice, ?string $text): void
    {
        $send = $this->sender();
        $signingUp = ChatRegistration::owns($choice) || ($choice === null && ChatRegistration::active($chat));
        $greeting = $choice === null && in_array(Str::lower(trim((string) $text)), ['hi', 'hello', 'hai', 'menu', 'start'], true);

        $pending = PendingRegistration::query()
            ->where('phone', $chat->phone)->whereNull('completed_at')->whereNotNull('details')
            ->latest('id')->first();

        if ($choice === ChatRegistration::RESTART || ($choice === ChatRegistration::RESUME && $pending === null)) {
            $this->signUp($chat);

            return;
        }

        if ($choice === ChatRegistration::RESUME) {
            $user = (new ChatRegistration($send, $this->registration))->resume($chat, $pending);

            if ($user !== null) {
                $this->welcome($user);
            }

            return;
        }

        if ($signingUp && ! $greeting) {
            $user = (new ChatRegistration($send, $this->registration))->handle($chat, $choice, $text);

            if ($user !== null) {
                $this->welcome($user);
            }

            return;
        }

        if ($choice === Demo::START && $this->usesForm('quiz')) {
            if (Demo::spend($send, $chat)) {
                $this->quizForm->sendDemo($send, $chat);
            }

            return;
        }

        if (Demo::owns($choice)) {
            (new Demo($send))->handle($chat, (string) $choice);

            return;
        }

        $demo = Demo::left($chat) ? [['id' => Demo::START, 'title' => '🎯 Try '.QuizQuestions::setSize().' questions']] : [];
        $restart = ['id' => ChatRegistration::RESTART, 'title' => '✏️ Start again'];

        match (true) {
            // Signing up already, here or on the website or app: carry on with
            // that rather than ask everything again.
            ChatRegistration::unfinished($chat) => $send->sendButtons($chat->wa_id, AssistantMessages::signUpUnfinished(), [
                ['id' => ChatRegistration::CARRY_ON, 'title' => '▶️ Carry on'], $restart, ...$demo,
            ]),
            $pending !== null => $send->sendButtons($chat->wa_id, AssistantMessages::signUpSaved($pending), [
                ['id' => ChatRegistration::RESUME, 'title' => '✅ Create account'], $restart, ...$demo,
            ]),
            $choice === self::REGISTER => $this->signUp($chat),
            default => $send->sendButtons($chat->wa_id, AssistantMessages::notRegistered(), [
                ...$demo,
                ['id' => self::REGISTER, 'title' => '✍️ Register'],
            ]),
        };
    }

    /** Sign-up from the start: the form when chosen and published, else the chat. */
    private function signUp(WhatsappChat $chat): void
    {
        if ($this->usesForm('register')) {
            $state = (array) ($chat->state ?? []);
            unset($state['register']);
            $chat->forceFill(['state' => $state])->save();

            $this->registration->send($this->sender(), $chat);

            return;
        }

        (new ChatRegistration($this->sender(), $this->registration))->start($chat);
    }

    /** A registered child's questions: the form when chosen and published, else the chat. */
    private function questions(WhatsappChat $chat, User $user, ?Student $student, string $choice): void
    {
        if ($student === null) {
            $this->menu($chat->wa_id, $user, null, null, body: AssistantMessages::noChild());

            return;
        }

        if (in_array($choice, [ChatQuiz::START, ChatQuiz::DAILY], true) && $this->usesForm('quiz')) {
            $daily = ChatQuiz::isDaily($choice, $student);

            QuizQuestions::freeLeft($student, $daily) === 0
                ? $this->nothingLeft($chat->wa_id, $user, $student, $daily)
                : $this->quizForm->send($this->sender(), $chat, $user, $student, daily: $daily);

            return;
        }

        (new ChatQuiz($this->sender(), $this->questions))->handle($chat, $user, $student, $choice);
    }

    /**
     * The admin chose the form for this ('quiz' or 'register') and Meta has
     * published it. Otherwise the chat does the same job.
     */
    private function usesForm(string $what): bool
    {
        return AppSettings::whatsappPrefersForm($what)
            && (QuikpairConnection::current()?->formReady($what) ?? false)
            // A sign-up that must ask the exam needs a form that has the
            // question; one set up before it did not, and the chat asks it.
            && ($what !== 'register' || ! RegistrationForm::asksCategory() || RegistrationForm::current());
    }

    /**
     * The menu: a list whose *Menu* button opens the options at once. With a
     * body, it closes another message - "payment received", "no certificate
     * yet" - so the options are one tap away, never a Menu button that only
     * sends this.
     */
    private function menu(string $to, User $user, ?Student $student, ?Subscription $subscription, ?string $body = null): void
    {
        $rows = [];
        $title = $this->bestTitle($user, $student);

        if ($student !== null) {
            // The daily quiz is everyone's; the feed only for a paid child.
            $rows[] = ['id' => ChatQuiz::DAILY, 'title' => '📅 Daily Quiz', 'description' => AssistantMessages::dailyRow(QuizQuestions::dailyStatus($student))];

            if (! QuizQuestions::dailyOnly($student)) {
                $free = QuizQuestions::freeLeft($student);
                $rows[] = ['id' => ChatQuiz::START, 'title' => '📝 Answer questions', 'description' => $free === null
                    ? 'A set of '.QuizQuestions::setSize().', one at a time'
                    : "{$free} free ".($free === 1 ? 'question' : 'questions').' left today'];
            }
        }

        if ($title !== null) {
            $rows[] = ['id' => self::CERTIFICATE, 'title' => '🏆 My certificate', 'description' => AssistantMessages::limit(ucfirst($title), 72)];
        }

        if ($student !== null && ! QuizQuestions::paid($subscription)) {
            $rows[] = ['id' => self::SUBSCRIBE, 'title' => '⭐ Subscribe', 'description' => AssistantMessages::limit(
                'Unlimited questions for '.AssistantMessages::name((string) $student->name).AssistantMessages::categorySuffix($student),
                72,
            )];
        }

        // Each child has their own plan, so a family with two needs to choose
        // which one is playing - and paying - here.
        if ($user->students()->count() > 1) {
            $rows[] = ['id' => self::SWITCH, 'title' => '🔄 Switch child', 'description' => AssistantMessages::limit(
                'Playing as '.AssistantMessages::name((string) ($student->name ?? $user->name)),
                72,
            )];
        }

        $rows[] = ['id' => self::LOG_IN, 'title' => '📱 Open '.AssistantMessages::brand(), 'description' => 'Signed in, no password needed'];
        $rows[] = ['id' => self::RESET, 'title' => '🔑 Reset password', 'description' => 'Choose a new password'];

        $this->sender()->sendList(
            $to,
            $body ?? AssistantMessages::greeting($student->name ?? $user->name, $subscription, $title),
            [['title' => 'Menu', 'rows' => $rows]],
            ['button' => '☰ Menu'],
        );
    }

    private function certificate(string $to, User $user, ?Student $student): void
    {
        $best = $this->best($user, $student);

        if ($best === null || $student === null) {
            $this->menu($to, $user, $student, $this->subscriptionOf($student), body: AssistantMessages::noCertificate());

            return;
        }

        $send = $this->sender();
        $caption = AssistantMessages::certificate($student->name ?? $user->name, TopperTitleText::inSentence($best));

        // The picture, uploaded to WhatsApp through QuikPair so nobody has to
        // fetch it from this server. Without the key's media:write (a key from
        // before it was asked for), by a short-lived signed link instead.
        try {
            $id = $send->uploadMedia(app(CertificateImage::class)->forStudent($student, $best), CertificateController::fileName((string) $student->name), 'image/png');
            $send->sendMedia($to, $id, 'image', ['caption' => $caption]);
        } catch (WhatsAppException $e) {
            Log::warning('WhatsApp assistant could not upload the certificate; sending it by link.', ['code' => $e->getMessage()]);

            try {
                $send->sendMedia($to, self::certificateUrl($student), 'image', ['caption' => $caption]);
            } catch (WhatsAppException $e) {
                Log::warning('WhatsApp assistant could not send the certificate.', ['code' => $e->getMessage()]);
            }
        }

        // And always the way on, in a message of its own - so even if the
        // picture never arrives, the chat does not stop here.
        $this->menu($to, $user, $student, $this->subscriptionOf($student), body: AssistantMessages::certificateNext());
    }

    /** The plans for the child this chat is playing as - each child pays for their own. */
    private function subscribe(string $to, User $user, ?Student $student, ?Subscription $subscription): void
    {
        if ($subscription !== null && QuizQuestions::paid($subscription)) {
            $this->menu($to, $user, $student, $subscription, body: AssistantMessages::alreadyPaid($subscription));

            return;
        }

        $this->withLink(
            $to,
            $user,
            fn (): string => $this->links->signIn($user, self::plansPath($student)),
            AssistantMessages::subscribe($subscription, $student),
            'Subscribe',
        );
    }

    /**
     * "Switch child": every child on the account, with the plan each is on, as
     * a list - tapping one comes back as `switch:{id}`.
     */
    private function children(string $to, User $user, ?Student $current): void
    {
        $rows = [];

        $students = $user->students()
            ->with(['examCategory', 'subscriptions.plan'])
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->limit(10)   // a list's limit
            ->get();

        foreach ($students as $student) {
            $rows[] = [
                'id' => self::SWITCH.':'.$student->id,
                'title' => AssistantMessages::limit(($student->id === $current?->id ? '✅ ' : '').AssistantMessages::name((string) $student->name), 24),
                'description' => AssistantMessages::limit(AssistantMessages::childPlan($student, $student->currentSubscription()), 72),
            ];
        }

        $this->sender()->sendList(
            $to,
            AssistantMessages::chooseChild(),
            [['title' => 'Children', 'rows' => $rows]],
            ['button' => 'Choose'],
        );
    }

    /**
     * Plays as another child from now on. Only one of this account's own: the id
     * came back from a list we sent, but a tap is still input, and checked.
     */
    private function switchTo(WhatsappChat $chat, User $user, int $studentId): void
    {
        $student = $user->students()->with(['grade', 'school', 'examCategory'])->whereKey($studentId)->first();

        if ($student === null) {
            $current = $chat->studentFor($user);
            $this->menu($chat->wa_id, $user, $current, $this->subscriptionOf($current));

            return;
        }

        // A set half-answered by the other child is dropped, not carried over.
        $chat->forceFill(['student_id' => $student->id, 'state' => null])->save();

        $subscription = $this->subscriptionOf($student);

        $this->menu($chat->wa_id, $user, $student, $subscription, body: AssistantMessages::switched($student, $subscription));
    }

    /** The plans page, opened on this child - each child has their own plan. */
    public static function plansPath(?Student $student): string
    {
        return $student === null ? '/app/subscription' : '/app/subscription?student='.$student->id;
    }

    private function subscriptionOf(?Student $student): ?Subscription
    {
        return $student === null ? null : CurrentSubscription::forStudent($student);
    }

    /**
     * A sign-in link behind a button - within the per-number allowance of links,
     * because each one is a way in without a password.
     *
     * @param  callable(): string  $url
     */
    private function withLink(string $to, User $user, callable $url, string $body, string $label, bool $reset = false): void
    {
        $key = 'wa-assistant:links:'.Sanitizer::phone($to);

        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('quiz.whatsapp_assistant.links_per_hour')))) {
            $student = WhatsappChat::query()->where('phone', Sanitizer::phone($to))->first()?->studentFor($user)
                ?? $user->defaultStudent();
            $this->menu($to, $user, $student, $this->subscriptionOf($student), body: AssistantMessages::tooManyLinks());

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
        $best = $this->best($user, $student);

        return $best === null ? null : TopperTitleText::inSentence($best);
    }

    /**
     * The top title itself - first of the list the app shows.
     *
     * @return array{scope: string, scope_id: int, place: string|null, period: string, period_key: string, rank: int, points: int, out_of: int, as_of: string|null}|null
     */
    private function best(User $user, ?Student $student): ?array
    {
        if ($student === null
            || ! AppSettings::certificatesEnabled()
            || ! CurrentSubscription::allows($student, Feature::Leaderboards)) {
            return null;
        }

        return ($this->titles)($student)[0] ?? null;
    }

    /** On a plan they paid for - not a trial, not lapsed. */
    private function sender(): QuikpairWhatsappService
    {
        /** @var QuikpairWhatsappService */
        return WhatsApp::driver('quikpair');
    }
}
