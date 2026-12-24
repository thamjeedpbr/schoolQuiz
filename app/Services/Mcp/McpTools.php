<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Services\Mcp\Tools\Tool;

/**
 * Every tool an assistant can be offered, in the order it usually needs them.
 * Adding a capability is a new Tool class and one line here.
 */
final class McpTools
{
    /** @var list<class-string<Tool>> */
    public const TOOLS = [
        Tools\GetCurrentUser::class,
        Tools\ListLookups::class,
        Tools\SearchQuestions::class,
        Tools\GetQuestion::class,
        Tools\QuestionBankStats::class,
        Tools\CreateQuestions::class,
        Tools\UpdateQuestion::class,
        Tools\VerifyQuestions::class,
        Tools\SetQuestionStatus::class,
        Tools\LinkTranslation::class,
        Tools\SetQuestionImage::class,
        Tools\GetQuestionGroup::class,
        Tools\CreateQuestionGroup::class,
        Tools\UpdateQuestionGroup::class,
        Tools\AddQuestionsToGroup::class,
        Tools\RemoveQuestionsFromGroup::class,
        Tools\ReorderQuestionGroup::class,
        Tools\RemoveQuestionGroupPhoto::class,
        Tools\GetUploadLink::class,
        Tools\CreateTopic::class,
        Tools\UpdateTopic::class,
        Tools\SaveSubject::class,
        Tools\SaveClass::class,
        Tools\SaveExamCategory::class,
        Tools\ListBanners::class,
        Tools\SaveBanner::class,
        Tools\GetGamification::class,
        Tools\SaveLevel::class,
        Tools\SetXpAfterLastLevel::class,
        Tools\SaveBadge::class,
        Tools\SaveReward::class,
        Tools\GamificationStats::class,
        Tools\GetLeaderboard::class,
        Tools\GetGamificationSettings::class,
        Tools\SaveGamificationSettings::class,
        Tools\SaveDailyQuizReminder::class,
        Tools\RefreshLeaderboards::class,
        Tools\ListNotificationTemplates::class,
        Tools\SaveNotificationTemplate::class,
        Tools\ListNotifications::class,
        Tools\SendNotification::class,
        Tools\ScheduleNotification::class,
        Tools\SendScheduledNotificationNow::class,
        Tools\CancelNotification::class,
    ];

    /**
     * The tools this connection may see. A read-only connection is never
     * offered a write tool, and McpServer refuses one called anyway.
     *
     * @return array<string, Tool>
     */
    public function available(bool $canWrite): array
    {
        $tools = [];

        foreach (self::TOOLS as $class) {
            $tool = app($class);

            if ($canWrite || ! $tool->writes()) {
                $tools[$tool->name()] = $tool;
            }
        }

        return $tools;
    }

    /** @return list<array<string, mixed>> */
    public function definitions(bool $canWrite): array
    {
        return array_values(array_map(fn (Tool $t): array => $t->definition(), $this->available($canWrite)));
    }
}
