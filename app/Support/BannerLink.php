<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\PushDestination;
use App\Models\QuestionGroup;

/**
 * The screens a home banner can open, chosen from a list instead of typed.
 *
 * The same destinations a notification has (PushDestination), but stored as the
 * path in `link_url`: that is what every released app already opens. Both apps
 * share these paths, and a test keeps every destination either here or left out
 * on purpose.
 */
final class BannerLink
{
    /** The panel's choice for an address typed by hand. */
    public const CUSTOM = 'custom';

    /** Banners are already on the home screen, and the website has no help desk page. */
    public const NOT_OFFERED = [PushDestination::Home, PushDestination::HelpDesk];

    private const PATHS = [
        'notifications' => '/app/notifications',
        'daily_quiz' => '/app/play?daily=1',
        'random_quiz' => '/app/play',
        'timed_quiz' => '/app/timed',
        'photo_quiz' => '/app/play?type=image_identify',
        'new_questions' => '/app/play?new=1',
        'smart_revision' => '/app/play?fix_it=1',
        'quizzes' => '/app/quizzes',
        'practice' => '/app/practice',
        'journey' => '/app/journey',
        'leaderboards' => '/app/leaderboards',
        'certificate' => '/app?certificate=1',
        'badges' => '/app/rewards',
        'progress' => '/app/progress',
        'subscription' => '/app/subscription',
        'profile' => '/app/profile',
        'tutorial' => '/app/tutorial',
    ];

    /** @return list<string> every destination a banner can be given */
    public static function keys(): array
    {
        return [...array_keys(self::PATHS), PushDestination::QuestionGroup->value];
    }

    /** @return array<string, array<string, string>> the dropdown, under headings */
    public static function grouped(): array
    {
        $offered = array_flip(self::keys());

        return array_filter(array_map(
            static fn (array $options): array => array_intersect_key($options, $offered),
            PushDestination::grouped(),
        ));
    }

    public static function path(PushDestination $destination, ?int $groupId = null): ?string
    {
        return $destination === PushDestination::QuestionGroup
            ? ($groupId === null ? null : "/app/quizzes/{$groupId}")
            : (self::PATHS[$destination->value] ?? null);
    }

    /**
     * What a stored link is in the dropdown: null for none, CUSTOM for an
     * address that is not one of the screens.
     *
     * @return array{0: string|null, 1: int|null} the choice, and the question group's id
     */
    public static function read(?string $url): array
    {
        if ($url === null || $url === '') {
            return [null, null];
        }

        if (preg_match('#^/app/(?:quizzes|groups)/([1-9]\d*)$#D', $url, $match) === 1) {
            return [PushDestination::QuestionGroup->value, (int) $match[1]];
        }

        $key = array_search($url, self::PATHS, true);

        return [$key === false ? self::CUSTOM : $key, null];
    }

    /** What the panel's list says a banner opens. */
    public static function label(?string $url): string
    {
        [$choice, $groupId] = self::read($url);

        return match (true) {
            $choice === null => '— no link —',
            $choice === self::CUSTOM => (string) $url,
            $groupId !== null => 'Question group: '.(QuestionGroup::query()->whereKey($groupId)->value('name') ?? 'deleted'),
            default => PushDestination::from($choice)->label(),
        };
    }
}
