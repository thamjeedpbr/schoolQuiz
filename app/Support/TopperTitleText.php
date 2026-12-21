<?php

declare(strict_types=1);

namespace App\Support;

/**
 * The words for a certificate title, for messages the server writes itself (the
 * WhatsApp assistant). A line-for-line port of the website's
 * `app/utils/topperTitle.ts` - and of the app's `TopperTitle` - so a family reads
 * the same sentence in WhatsApp as on the home screen. Change all three together.
 *
 * Takes one entry of FindTopperTitles.
 */
final class TopperTitleText
{
    private const PERIOD_WORDS = [
        'daily' => "Today's",
        'weekly' => "This week's",
        'monthly' => "This month's",
        'yearly' => "This year's",
        'all_time' => 'The all-time',
    ];

    private const PERIOD_TAIL = [
        'daily' => 'today',
        'weekly' => 'this week',
        'monthly' => 'this month',
        'yearly' => 'this year',
        'all_time' => 'of all time',
    ];

    /**
     * "Today's topper at GUPS Kottooli" for first place; "4th in Kozhikode
     * district this week" for the rest of the top ten.
     *
     * @param  array{scope: string, place: string|null, period: string, rank: int}  $title
     */
    public static function text(array $title): string
    {
        $where = self::where($title['scope'], $title['place'] ?? null);

        if ($title['rank'] === 1) {
            return (self::PERIOD_WORDS[$title['period']] ?? "Today's").' topper '.$where;
        }

        return self::ordinal($title['rank']).' '.$where.' '.(self::PERIOD_TAIL[$title['period']] ?? 'today');
    }

    /**
     * The same, mid-sentence: "You're today's topper…", "You're 4th…".
     *
     * @param  array{scope: string, place: string|null, period: string, rank: int}  $title
     */
    public static function inSentence(array $title): string
    {
        return lcfirst(self::text($title));
    }

    /** 1 -> "1st", 2 -> "2nd", 11 -> "11th", 22 -> "22nd". */
    public static function ordinal(int $n): string
    {
        $tens = $n % 100;

        if ($tens >= 11 && $tens <= 13) {
            return $n.'th';
        }

        return $n.([1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th');
    }

    private static function where(string $scope, ?string $place): string
    {
        $place = (string) $place;

        return match ($scope) {
            'overall' => 'on Hywill',
            'school' => $place !== '' ? "at {$place}" : 'in your school',
            'district' => $place !== '' ? "in {$place} district" : 'in your district',
            'sub_district' => $place !== '' ? "in {$place} sub-district" : 'in your sub-district',
            'state' => $place !== '' ? "in {$place}" : 'in your state',
            default => $place !== '' ? "in {$place}" : 'in your class',
        };
    }
}
