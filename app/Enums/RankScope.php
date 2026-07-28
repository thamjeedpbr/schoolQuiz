<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

enum RankScope: string
{
    use HasEnumHelpers;

    case Overall = 'overall';
    case Subject = 'subject';
    case Grade = 'grade';
    case School = 'school';
    case SubDistrict = 'sub_district';
    case District = 'district';
    case State = 'state';

    /**
     * The daily_user_stats column this scope groups by. Null means no grouping
     * column - the scope covers everyone.
     */
    public function column(): ?string
    {
        return match ($this) {
            self::Overall, self::Subject => null,
            self::Grade => 'user_grade_id',
            self::School => 'school_id',
            self::SubDistrict => 'sub_district_id',
            self::District => 'district_id',
            self::State => 'state_id',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Overall => 'Overall',
            self::Subject => 'Subject',
            self::Grade => 'Class',
            self::School => 'School',
            self::SubDistrict => 'Sub District',
            self::District => 'District',
            self::State => 'State',
        };
    }
}
