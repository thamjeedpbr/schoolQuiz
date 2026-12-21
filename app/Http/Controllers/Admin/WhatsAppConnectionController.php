<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Quikpair\ConnectQuikpair;
use App\Actions\Quikpair\DisconnectQuikpair;
use App\Actions\Quikpair\SetUpWhatsappForms;
use App\Actions\Quikpair\SyncQuikpairConnection;
use App\Models\QuikpairConnection;
use App\Services\Quikpair\QuikpairClient;
use App\Services\Quikpair\QuikpairException;
use App\Support\AppSettings;
use App\Support\WhatsappInbound;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * System -> WhatsApp: "Connect with QuikPair".
 *
 * The admin is sent to QuikPair's approval screen, says Allow, and comes back to
 * `callback` with a one-time code that ConnectQuikpair swaps for an API key
 * server to server. `state` (kept in the session) ties the return to the
 * click that started it, so a forged link cannot connect somebody else's key.
 */
final class WhatsAppConnectionController extends AdminController
{
    private const STATE_KEY = 'quikpair_connect_state';

    public function show(): View
    {
        $connection = QuikpairConnection::current();

        return $this->view('whatsapp.show', [
            'connection' => $connection,
            'driver' => $connection !== null ? 'quikpair' : (string) config('whatsapp.default'),
            'enabled' => (bool) config('whatsapp.enabled', true),
            'method' => AppSettings::phoneVerificationMethod(),
            'webhookUrl' => (string) (config('whatsapp.drivers.quikpair.webhook_url') ?: route('api.v1.webhooks.quikpair')),
            'assistantOn' => AppSettings::whatsappAssistantChosen(),
            'siteUrl' => (string) config('quiz.whatsapp_assistant.site_url'),
            'assistantWorking' => AppSettings::whatsappAssistantEnabled(),
            'forms' => collect(SetUpWhatsappForms::FORMS)->keys()->mapWithKeys(fn (string $form): array => [$form => [
                'url' => SetUpWhatsappForms::dataUrl($form),
                'byForm' => AppSettings::whatsappPrefersForm($form),
            ]])->all(),
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        $state = Str::random(40);
        $request->session()->put(self::STATE_KEY, $state);

        $query = http_build_query([
            'app' => config('app.name', 'SchoolQuiz'),
            'return_url' => route('admin.whatsapp.callback'),
            'state' => $state,
            'abilities' => (array) config('whatsapp.drivers.quikpair.abilities'),
        ]);

        // http_build_query writes abilities[0]=…; QuikPair reads abilities[]=….
        $query = (string) preg_replace('/abilities%5B\d+%5D=/', 'abilities%5B%5D=', $query);

        return redirect()->away(config('whatsapp.drivers.quikpair.connect_url').'?'.$query);
    }

    public function callback(Request $request, ConnectQuikpair $connect): RedirectResponse
    {
        $expected = $request->session()->pull(self::STATE_KEY);
        $code = (string) $request->query('code', '');

        if (! is_string($expected) || ! hash_equals($expected, (string) $request->query('state', '')) || $code === '') {
            return $this->failed('That QuikPair connection link was not started here or has already been used. Please connect again.');
        }

        try {
            $connection = $connect($code, route('admin.whatsapp.callback'), $request->user()?->id);
        } catch (QuikpairException $e) {
            return $this->failed("QuikPair refused the connection ({$e->errorCode}). Please connect again.");
        }

        $message = 'Connected to QuikPair'.($connection->display_phone_number ? " ({$connection->display_phone_number})" : '').'.';

        if ($connection->webhook_error !== null || $connection->otp_template_error !== null) {
            $message .= ' Some setup steps need attention - see below.';
        }

        return $this->done('admin.whatsapp.show', $message);
    }

    public function refresh(SyncQuikpairConnection $sync): RedirectResponse
    {
        $connection = $this->connection();
        $sync($connection);

        return $this->done('admin.whatsapp.show', 'Refreshed from QuikPair.');
    }

    public function retrySetup(ConnectQuikpair $connect): RedirectResponse
    {
        $connection = $this->connection();

        if ($connection->webhook_secret === null) {
            $connect->registerWebhook($connection);
        }

        if ($connection->otp_template_status === null) {
            $connect->ensureOtpTemplate($connection);
        }

        return $this->done('admin.whatsapp.show', 'Setup retried.');
    }

    public function testWebhook(): RedirectResponse
    {
        $connection = $this->connection();

        if ($connection->webhook_endpoint_id === null) {
            return $this->failed('No webhook is registered yet. Retry setup first.');
        }

        try {
            $result = QuikpairClient::fromConfig($connection->api_key, $connection->base_url)
                ->testWebhookEndpoint($connection->webhook_endpoint_id);
        } catch (QuikpairException $e) {
            return $this->failed("QuikPair could not send the test ({$e->errorCode}).");
        }

        return ($result['delivered'] ?? false)
            ? $this->done('admin.whatsapp.show', 'Test event delivered: QuikPair can reach this app.')
            : $this->failed('QuikPair could not reach this app (HTTP '.($result['response_status'] ?? '?').'). Check the webhook URL is public https.');
    }

    /** The WhatsApp assistant's switch - the same setting as System -> Settings. */
    public function assistant(Request $request): RedirectResponse
    {
        $on = $request->boolean('on');

        if ($on && ! WhatsappInbound::canConverse()) {
            return $this->failed('Connect WhatsApp first - the assistant answers through QuikPair.');
        }

        AppSettings::set(AppSettings::WHATSAPP_ASSISTANT, $on, $request->user()?->id);

        return $this->done('admin.whatsapp.show', $on ? 'The WhatsApp assistant is on.' : 'The WhatsApp assistant is off.');
    }

    /** Form or chat, for questions and for sign-up. */
    public function assistantStyle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'quiz' => ['required', 'in:form,chat'],
            'register' => ['required', 'in:form,chat'],
        ]);

        AppSettings::set(AppSettings::WHATSAPP_QUIZ_STYLE, $validated['quiz'], $request->user()?->id);
        AppSettings::set(AppSettings::WHATSAPP_REGISTER_STYLE, $validated['register'], $request->user()?->id);

        return $this->done('admin.whatsapp.show', 'Saved.');
    }

    /** Create (or re-create) one WhatsApp form at Meta. */
    public function setUpForm(string $form, SetUpWhatsappForms $setUp): RedirectResponse
    {
        abort_unless(array_key_exists($form, SetUpWhatsappForms::FORMS), 404);

        try {
            $connection = $setUp($this->connection(), $form);
        } catch (QuikpairException $e) {
            return $this->failed("QuikPair could not create the form ({$e->errorCode}): {$e->getMessage()}");
        }

        return $connection->formReady($form)
            ? $this->done('admin.whatsapp.show', 'Form published - WhatsApp now uses it.')
            : $this->failed('Meta has not published the form yet - see the problems below, or press Refresh later.');
    }

    public function disconnect(DisconnectQuikpair $disconnect): RedirectResponse
    {
        $disconnect($this->connection());

        return $this->done('admin.whatsapp.show', 'Disconnected. Also revoke the "'.config('app.name').'" key in QuikPair under WhatsApp -> API & Webhooks.');
    }

    private function connection(): QuikpairConnection
    {
        return QuikpairConnection::current() ?? abort(404);
    }

    private function failed(string $message): RedirectResponse
    {
        return redirect()->route('admin.whatsapp.show')->with('error', $message);
    }
}
