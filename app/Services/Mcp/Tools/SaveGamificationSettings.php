<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\LeaderboardRefreshGroup;
use App\Enums\RankScope;
use App\Http\Controllers\Admin\SettingsController;
use App\Services\Mcp\GamificationSettings;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use App\Services\Ranking\LeaderboardRefresher;
use App\Support\AppSettings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

/** System -> Settings: its gamification part, with the screen's own rules and save. */
final class SaveGamificationSettings extends Tool
{
    private const SWITCHES = [
        AppSettings::SHOW_ANSWER_EXPLANATIONS,
        AppSettings::CERTIFICATES_ENABLED,
        AppSettings::CERTIFICATE_RANK_LIMIT,
    ];

    public function __construct(private readonly GamificationSettings $settings) {}

    public function name(): string
    {
        return 'save_gamification_settings';
    }

    public function title(): string
    {
        return 'Change the gamification settings';
    }

    public function description(): string
    {
        return 'Changes the site-wide switches sent and keeps the rest: answer explanations, ranking certificates, and how often each group of leaderboards is rebuilt. They apply to every student in every exam category straight away, so say what will change and wait for a yes. Read get_gamification_settings first. Administrators only.';
    }

    public function inputSchema(): array
    {
        $properties = [
            AppSettings::SHOW_ANSWER_EXPLANATIONS => ['type' => 'boolean', 'description' => 'Show a question\'s explanation after a student answers it (except questions whose own show_explanation is off).'],
            AppSettings::CERTIFICATES_ENABLED => ['type' => 'boolean', 'description' => 'Offer students ranking certificates, on the home screen and the leaderboard.'],
            AppSettings::CERTIFICATE_RANK_LIMIT => ['type' => 'integer', 'minimum' => -1, 'description' => 'Leaderboard certificates go down to this place: 10 = 1st to 10th. -1 = no limit; 0 is refused. The home screen has its own limits, home_certificate_rank_*.'],
        ];

        foreach (RankScope::cases() as $scope) {
            $properties[AppSettings::homeCertificateRankKey($scope)] = [
                'type' => 'integer',
                'minimum' => 1,
                'description' => "The home screen's (and WhatsApp's) certificate goes down to this place on the {$scope->label()} board: 5 = 1st to 5th.",
            ];
        }

        foreach (LeaderboardRefreshGroup::cases() as $group) {
            $properties[$group->settingKey()] = [
                'type' => 'integer',
                'enum' => LeaderboardRefresher::INTERVALS,
                'description' => "{$group->label()}: minutes between rebuilds. 0 = nightly at ".LeaderboardRefresher::NIGHTLY_AT.'.'
                    .($group === LeaderboardRefreshGroup::Longer ? ' These cost the server the most: keep them hourly or slower once there are many students.' : ''),
            ];
        }

        return self::schema($properties);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('manage-settings');
        $this->refuseUnknown($args);

        if ($args === []) {
            throw new ToolError('Send at least one setting to change.');
        }

        // The panel's form names the intervals leaderboard_refresh[group].
        $input = Arr::only($args, self::SWITCHES);

        foreach (RankScope::cases() as $scope) {
            if (array_key_exists(AppSettings::homeCertificateRankKey($scope), $args)) {
                $input[AppSettings::HOME_CERTIFICATE_RANK][$scope->value] = $args[AppSettings::homeCertificateRankKey($scope)];
            }
        }

        foreach (LeaderboardRefreshGroup::cases() as $group) {
            if (array_key_exists($group->settingKey(), $args)) {
                $input['leaderboard_refresh'][$group->value] = $args[$group->settingKey()];
            }
        }

        $rules = Arr::only(SettingsController::rules(), [
            ...array_keys($input),
            ...(isset($input[AppSettings::HOME_CERTIFICATE_RANK]) ? [AppSettings::HOME_CERTIFICATE_RANK.'.*'] : []),
            ...(isset($input['leaderboard_refresh']) ? ['leaderboard_refresh.*'] : []),
        ]);
        $validator = Validator::make($input, $rules);

        if ($validator->fails()) {
            throw new ToolError('Validation failed. Fix these fields and try again.', [
                'errors' => collect($validator->errors()->toArray())
                    ->mapWithKeys(fn (array $messages, string $key): array => [str_replace('.', '_', $key) => $messages])
                    ->all(),
            ]);
        }

        $before = $this->settings->values();
        SettingsController::store($validator->validated(), $context->user->id);
        $after = $this->settings->values();

        $changed = array_filter($after, fn (bool|int $value, string $key): bool => $value !== $before[$key], ARRAY_FILTER_USE_BOTH);
        $context->summary = $changed === [] ? 'gamification settings: nothing changed' : 'gamification settings: '.implode(', ', array_map(
            fn (string $key): string => $key.' '.json_encode($before[$key]).' -> '.json_encode($after[$key]),
            array_keys($changed),
        ));

        return ['changed' => array_keys($changed), 'before' => $before, 'settings' => $after];
    }
}
