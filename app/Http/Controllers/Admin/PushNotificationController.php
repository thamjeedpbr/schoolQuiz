<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\SendPushBroadcast;
use App\Enums\Medium;
use App\Models\DeviceToken;
use App\Models\Grade;
use App\Models\PushBroadcast;
use App\Models\User;
use App\Services\Push\FcmClient;
use App\Support\PushCredentials;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * System -> Push notifications.
 *
 * Connect Firebase (paste or upload the service-account JSON), then send an
 * announcement to every family, a class, a medium, or one account. Each lands
 * in the app's inbox and as a push on the account's Android phones and
 * browsers. Badges, level-ups and help-desk replies push on their own once
 * Firebase is connected.
 *
 * Administrators only (`can:manage-settings`): a message to every family is not
 * something an editor should be able to send by accident.
 */
final class PushNotificationController extends AdminController
{
    public function index(): View
    {
        $account = PushCredentials::serviceAccount();

        return $this->view('push.index', [
            'connected' => $account !== null,
            'projectId' => $account['project_id'] ?? null,
            'clientEmail' => $account['client_email'] ?? null,
            'fromPanel' => PushCredentials::fromPanel(),
            'platforms' => config('quiz.push.platforms'),
            'deviceCounts' => DeviceToken::query()
                ->selectRaw('platform, count(*) as aggregate')
                ->groupBy('platform')
                ->pluck('aggregate', 'platform')
                ->map(fn ($n): int => (int) $n)
                ->all(),
            'grades' => Grade::query()->orderBy('number')->pluck('number', 'id')
                ->map(fn ($n): string => "Class {$n}")
                ->all(),
            'mediums' => collect(Medium::cases())
                ->mapWithKeys(fn (Medium $m): array => [$m->value => $m->label()])
                ->all(),
            'broadcasts' => PushBroadcast::query()
                ->with(['grade', 'account', 'sender'])
                ->latest('id')
                ->limit(20)
                ->get(),
            'titleMax' => (int) config('quiz.push.title_max'),
            'bodyMax' => (int) config('quiz.push.body_max'),
        ]);
    }

    public function saveCredentials(Request $request): RedirectResponse
    {
        $request->validate([
            'credentials_file' => ['nullable', 'file', 'max:32'],
            'credentials_json' => ['nullable', 'string', 'max:20000'],
        ]);

        $file = $request->file('credentials_file');
        $json = $file instanceof UploadedFile
            ? (string) file_get_contents($file->getRealPath())
            : trim((string) $request->input('credentials_json'));

        if ($json === '') {
            throw ValidationException::withMessages([
                'credentials_json' => 'Choose the service-account JSON file, or paste its contents.',
            ]);
        }

        if (PushCredentials::parse($json) === null) {
            throw ValidationException::withMessages([
                'credentials_json' => 'That is not a Firebase service-account key. In the Firebase console open Project settings → Service accounts → Generate new private key, and use the file it downloads.',
            ]);
        }

        PushCredentials::store($json, $request->user()?->id);

        $problem = app(FcmClient::class)->check();

        return $problem === null
            ? $this->done('admin.push.index', 'Firebase connected. Pushes go out from now on.')
            : redirect()->route('admin.push.index')->withErrors(['credentials_json' => 'Saved, but '.lcfirst($problem)]);
    }

    public function removeCredentials(): RedirectResponse
    {
        PushCredentials::forget();

        return $this->done('admin.push.index', PushCredentials::ready()
            ? 'Removed. The server\'s FCM_CREDENTIALS is still in use.'
            : 'Firebase disconnected. No pushes are sent; the in-app inbox carries on.');
    }

    public function check(FcmClient $fcm): RedirectResponse
    {
        $problem = $fcm->check();

        return $problem === null
            ? $this->done('admin.push.index', 'Google accepted the service account.')
            : redirect()->route('admin.push.index')->withErrors(['credentials_json' => $problem]);
    }

    public function send(Request $request, SendPushBroadcast $send): RedirectResponse
    {
        $titleMax = (int) config('quiz.push.title_max');
        $bodyMax = (int) config('quiz.push.body_max');

        $data = $request->validate([
            'title_en' => ['nullable', 'string', "max:{$titleMax}", 'required_without:title_ml'],
            'title_ml' => ['nullable', 'string', "max:{$titleMax}"],
            'body_en' => ['nullable', 'string', "max:{$bodyMax}", 'required_without:body_ml'],
            'body_ml' => ['nullable', 'string', "max:{$bodyMax}"],
            'audience' => ['required', Rule::in(['everyone', 'account'])],
            'grade_id' => ['nullable', 'integer', Rule::exists('grades', 'id')],
            'medium' => ['nullable', Rule::enum(Medium::class)],
            'account' => ['nullable', 'string', 'max:255', 'required_if:audience,account'],
        ], [
            'title_en.required_without' => 'Write a title in English, Malayalam or both.',
            'body_en.required_without' => 'Write the message in English, Malayalam or both.',
            'account.required_if' => 'Give the email or phone number of the account to send to.',
        ]);

        $account = null;

        if ($data['audience'] === 'account') {
            $account = User::findByLogin((string) $data['account'])
                ?? throw ValidationException::withMessages(['account' => 'No account has that email or phone number.']);
        }

        $broadcast = $send(
            ['ml' => $data['title_ml'] ?? null, 'en' => $data['title_en'] ?? null],
            ['ml' => $data['body_ml'] ?? null, 'en' => $data['body_en'] ?? null],
            $request->user(),
            isset($data['grade_id']) ? (int) $data['grade_id'] : null,
            isset($data['medium']) ? Medium::from($data['medium']) : null,
            $account,
        );

        $note = PushCredentials::ready()
            ? ''
            : ' Firebase is not connected, so it goes to the in-app inbox only.';

        return $this->done('admin.push.index', $broadcast->status === PushBroadcast::SENT
            ? "Sent to {$broadcast->accounts} ".str('account')->plural($broadcast->accounts).'.'.$note
            : 'Queued. It goes out as the queue worker reaches it.'.$note);
    }
}
