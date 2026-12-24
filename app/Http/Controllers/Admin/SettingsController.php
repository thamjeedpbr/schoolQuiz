<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\AppScreen;
use App\Enums\LeaderboardRefreshGroup;
use App\Enums\PhoneVerificationMethod;
use App\Enums\RankScope;
use App\Models\StorageConnection;
use App\Services\Ranking\LeaderboardRefresher;
use App\Services\Uploads\StorageDisks;
use App\Support\AppSettings;
use App\Support\WhatsappInbound;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * System -> Settings: site-wide switches that take effect without a deploy.
 *
 * Administrators only (`can:manage-settings` on the routes). Each switch is a
 * row in `settings`; Support\AppSettings reads them and falls back to
 * config/quiz.php for any never saved.
 */
final class SettingsController extends AdminController
{
    /** Shared with the AI connector's set_xp_after_last_level. */
    public const LEVEL_ENDLESS_STEP_RULES = ['required', 'integer', 'min:10', 'max:1000000'];

    private const IMAGE_FORMATS = [
        'webp' => 'WebP (smallest)',
        'keep' => 'The format they were uploaded in',
    ];

    /** Uploads and storage: saved as they are, whenever the form sends them. */
    private const UPLOAD_SETTINGS = [
        AppSettings::STORAGE_DISK,
        AppSettings::PRIVATE_STORAGE_DISK,
        AppSettings::COMPRESS_IMAGES,
        AppSettings::COMPRESS_FILES,
        AppSettings::IMAGE_FORMAT,
        AppSettings::IMAGE_QUALITY,
        AppSettings::IMAGE_MAX_SIDE,
    ];

    public function edit(LeaderboardRefresher $refresher): View
    {
        return $this->view('settings.edit', [
            'showAnswerExplanations' => AppSettings::showAnswerExplanations(),
            'extraStudentsEnabled' => AppSettings::extraStudentsEnabled(),
            'requireCompleteProfile' => AppSettings::requireCompleteProfile(),
            'certificatesEnabled' => AppSettings::certificatesEnabled(),
            'certificateRankLimit' => AppSettings::certificateRankLimit() ?? -1,
            'homeCertificateRanks' => collect(RankScope::cases())
                ->mapWithKeys(fn (RankScope $scope): array => [$scope->value => AppSettings::homeCertificateRank($scope)])
                ->all(),
            'appScreens' => AppScreen::options(),
            'screenshotBlocked' => array_map(
                fn (AppScreen $screen): string => $screen->value,
                AppSettings::screenshotBlockedScreens(),
            ),
            'levelEndlessStep' => AppSettings::levelEndlessStep(),
            'whatsappAssistant' => AppSettings::whatsappAssistantChosen(),
            'whatsappCanConverse' => WhatsappInbound::canConverse(),
            'phoneVerificationMethod' => AppSettings::chosenPhoneVerificationMethod()->value,
            'phoneVerificationOptions' => collect(PhoneVerificationMethod::cases())
                ->mapWithKeys(fn (PhoneVerificationMethod $m): array => [$m->value => $m->label()])
                ->all(),
            'whatsappInboundReady' => WhatsappInbound::ready(),
            // Chosen, but off in practice until WhatsApp is connected again.
            'whatsappPaused' => AppSettings::chosenPhoneVerificationMethod() === PhoneVerificationMethod::Whatsapp
                && ! WhatsappInbound::ready(),
            'pictureDisk' => StorageDisks::forPictures(),
            'pictureDisks' => StorageDisks::pictureOptions(),
            'privateDisk' => StorageDisks::forPrivateFiles(),
            'privateDisks' => StorageDisks::privateOptions(),
            'storageConnections' => StorageConnection::query()->orderBy('name')->get(),
            'compressImages' => AppSettings::compressImages(),
            'compressFiles' => AppSettings::compressFiles(),
            'imageFormat' => AppSettings::imageFormat(),
            'imageFormats' => self::IMAGE_FORMATS,
            'imageQuality' => AppSettings::imageQuality(),
            'imageMaxSide' => AppSettings::imageMaxSide(),
            'leaderboardGroups' => collect(LeaderboardRefreshGroup::cases())
                ->map(fn (LeaderboardRefreshGroup $group): array => [
                    'group' => $group,
                    'interval' => $refresher->interval($group),
                    'record' => $refresher->record($group),
                    'next' => $refresher->nextUpdateAt($group),
                ])
                ->all(),
            'leaderboardIntervals' => collect(LeaderboardRefresher::INTERVALS)
                ->mapWithKeys(fn (int $m): array => [$m => self::intervalLabel($m)])
                ->all(),
        ]);
    }

    /** Settings -> Leaderboards -> "Refresh now": the next scheduler minute rebuilds it. */
    public function refreshLeaderboards(Request $request, LeaderboardRefresher $refresher): RedirectResponse
    {
        $data = $request->validate([
            'group' => ['required', Rule::enum(LeaderboardRefreshGroup::class)],
        ]);

        $group = LeaderboardRefreshGroup::from($data['group']);
        $refresher->request($group);

        return $this->done('admin.settings.index', $group->label().' will be rebuilt within a minute.');
    }

    private static function intervalLabel(int $minutes): string
    {
        return match (true) {
            $minutes === 0 => 'Nightly at '.LeaderboardRefresher::NIGHTLY_AT.' (quietest)',
            $minutes === 1 => 'Every minute (live)',
            $minutes < 60 => "Every {$minutes} minutes",
            $minutes === 60 => 'Every hour',
            default => 'Every '.intdiv($minutes, 60).' hours',
        };
    }

    public function update(Request $request): RedirectResponse
    {
        self::store($request->validate(self::rules()), $request->user()?->id);

        return $this->done('admin.settings.index', 'Settings saved.');
    }

    /**
     * The screen's rules. The AI connector's save_gamification_settings takes
     * the ones for the fields it was sent, so the two cannot drift.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'show_answer_explanations' => ['required', 'boolean'],
            'extra_students_enabled' => ['sometimes', 'boolean'],
            'require_complete_profile' => ['sometimes', 'boolean'],
            'certificates_enabled' => ['sometimes', 'boolean'],
            // 1st down to this place; -1 = no limit. 0 would offer nobody one.
            'certificate_rank_limit' => ['sometimes', 'integer', 'min:-1', 'not_in:0'],
            // The home screen's own limit, one per kind of board.
            'home_certificate_rank' => ['sometimes', 'array:'.implode(',', RankScope::values())],
            'home_certificate_rank.*' => ['integer', 'min:1', 'max:100000'],
            // One 0/1 per screen, so unticking every one still reaches us.
            'screenshot_blocked' => ['sometimes', 'array:'.implode(',', AppScreen::values())],
            'screenshot_blocked.*' => ['boolean'],
            'level_endless_step' => ['sometimes', ...self::LEVEL_ENDLESS_STEP_RULES],
            'whatsapp_assistant' => [
                'sometimes',
                'boolean',
                // Turned on with nothing to send through, it would quietly answer
                // nobody - say why instead.
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ((bool) $value && ! AppSettings::whatsappAssistantChosen() && ! WhatsappInbound::canConverse()) {
                        $fail('Connect WhatsApp first (System → WhatsApp → Connect with QuikPair). The assistant answers through QuikPair.');
                    }
                },
            ],
            'storage_disk' => ['sometimes', Rule::in(array_keys(StorageDisks::pictureOptions()))],
            'private_storage_disk' => ['sometimes', Rule::in(array_keys(StorageDisks::privateOptions()))],
            'compress_images' => ['sometimes', 'boolean'],
            'compress_files' => ['sometimes', 'boolean'],
            'image_format' => ['sometimes', Rule::in(array_keys(self::IMAGE_FORMATS))],
            'image_quality' => ['sometimes', 'integer', 'min:40', 'max:95'],
            'image_max_side' => ['sometimes', 'integer', 'min:320', 'max:6000'],
            'leaderboard_refresh' => ['sometimes', 'array'],
            'leaderboard_refresh.*' => ['integer', Rule::in(LeaderboardRefresher::INTERVALS)],
            'phone_verification_method' => [
                'sometimes',
                Rule::enum(PhoneVerificationMethod::class),
                // A wa.me link needs our number, and the webhook its secret.
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value === PhoneVerificationMethod::Whatsapp->value
                        && AppSettings::chosenPhoneVerificationMethod() !== PhoneVerificationMethod::Whatsapp
                        && ! WhatsappInbound::ready()) {
                        $fail('Connect WhatsApp first (System → WhatsApp → Connect with QuikPair). Without our number and its webhook, families would get a link that cannot work.');
                    }
                },
            ],
        ];
    }

    /**
     * Saves the validated settings that were sent and leaves the rest alone.
     *
     * @param  array<string, mixed>  $data
     */
    public static function store(array $data, ?int $by): void
    {
        if (array_key_exists('phone_verification_method', $data)) {
            AppSettings::set(
                AppSettings::PHONE_VERIFICATION_METHOD,
                $data['phone_verification_method'],
                $by,
            );
        }

        if (array_key_exists('show_answer_explanations', $data)) {
            AppSettings::set(
                AppSettings::SHOW_ANSWER_EXPLANATIONS,
                (bool) $data['show_answer_explanations'],
                $by,
            );
        }

        if (array_key_exists('extra_students_enabled', $data)) {
            AppSettings::set(
                AppSettings::EXTRA_STUDENTS_ENABLED,
                (bool) $data['extra_students_enabled'],
                $by,
            );
        }

        if (array_key_exists('require_complete_profile', $data)) {
            AppSettings::set(
                AppSettings::REQUIRE_COMPLETE_PROFILE,
                (bool) $data['require_complete_profile'],
                $by,
            );
        }

        if (array_key_exists('certificates_enabled', $data)) {
            AppSettings::set(
                AppSettings::CERTIFICATES_ENABLED,
                (bool) $data['certificates_enabled'],
                $by,
            );
        }

        if (array_key_exists('certificate_rank_limit', $data)) {
            AppSettings::set(
                AppSettings::CERTIFICATE_RANK_LIMIT,
                (int) $data['certificate_rank_limit'],
                $by,
            );
        }

        foreach (RankScope::cases() as $scope) {
            if (isset($data['home_certificate_rank'][$scope->value])) {
                AppSettings::set(
                    AppSettings::homeCertificateRankKey($scope),
                    (int) $data['home_certificate_rank'][$scope->value],
                    $by,
                );
            }
        }

        if (array_key_exists('screenshot_blocked', $data)) {
            AppSettings::set(
                AppSettings::SCREENSHOT_BLOCKED_SCREENS,
                array_keys(array_filter($data['screenshot_blocked'])),
                $by,
            );
        }

        if (array_key_exists('level_endless_step', $data)) {
            AppSettings::set(
                AppSettings::LEVEL_ENDLESS_STEP,
                (int) $data['level_endless_step'],
                $by,
            );
        }

        if (array_key_exists('whatsapp_assistant', $data)) {
            AppSettings::set(
                AppSettings::WHATSAPP_ASSISTANT,
                (bool) $data['whatsapp_assistant'],
                $by,
            );
        }

        foreach (self::UPLOAD_SETTINGS as $key) {
            if (array_key_exists($key, $data)) {
                AppSettings::set($key, $data[$key], $by);
            }
        }

        foreach (LeaderboardRefreshGroup::cases() as $group) {
            if (isset($data['leaderboard_refresh'][$group->value])) {
                AppSettings::set(
                    $group->settingKey(),
                    (int) $data['leaderboard_refresh'][$group->value],
                    $by,
                );
            }
        }
    }
}
