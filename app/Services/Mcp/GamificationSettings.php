<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\LeaderboardRefreshGroup;
use App\Enums\RankScope;
use App\Http\Controllers\Admin\PushNotificationController;
use App\Services\Ranking\LeaderboardRefresher;
use App\Support\AppSettings;
use App\Support\PushCredentials;

/** How the gamification switches of System -> Settings and Push notifications read to an assistant. */
final class GamificationSettings
{
    public function __construct(private readonly LeaderboardRefresher $refresher) {}

    /**
     * Named as save_gamification_settings takes them.
     *
     * @return array<string, bool|int>
     */
    public function values(): array
    {
        $values = [
            AppSettings::SHOW_ANSWER_EXPLANATIONS => AppSettings::showAnswerExplanations(),
            AppSettings::CERTIFICATES_ENABLED => AppSettings::certificatesEnabled(),
            AppSettings::CERTIFICATE_RANK_LIMIT => AppSettings::certificateRankLimit() ?? -1,
        ];

        foreach (RankScope::cases() as $scope) {
            $values[AppSettings::homeCertificateRankKey($scope)] = AppSettings::homeCertificateRank($scope);
        }

        foreach (LeaderboardRefreshGroup::cases() as $group) {
            $values[$group->settingKey()] = $this->refresher->interval($group);
        }

        return $values;
    }

    /** @return list<array<string, mixed>> each group of boards: how often, when last, when next */
    public function leaderboards(): array
    {
        return array_map(function (LeaderboardRefreshGroup $group): array {
            $record = $this->refresher->record($group);

            return [
                'group' => $group->value,
                'boards_in_it' => $group->label(),
                'refresh_every_minutes' => $this->refresher->interval($group),
                'last_rebuilt' => QuestionPresenter::date($record?->built_at),
                'boards_built' => $record?->boards,
                'took_ms' => $record?->duration_ms,
                'next_rebuild' => QuestionPresenter::date($this->refresher->nextUpdateAt($group)) ?? 'within a minute',
            ];
        }, LeaderboardRefreshGroup::cases());
    }

    /** @return array<string, mixed> named as save_daily_quiz_reminder takes them */
    public function reminder(): array
    {
        $values = [];

        foreach (PushNotificationController::reminderForm() as $field => $value) {
            $values[substr($field, strlen('reminder_'))] = $value;
        }

        return [...$values, 'firebase_connected' => PushCredentials::ready()];
    }
}
