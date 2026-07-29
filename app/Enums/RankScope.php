<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * Who a student is ranked against.
 *
 * Subject and exam category are deliberately NOT scopes: they are filters that
 * combine with every scope, which is what makes "USS Maths toppers in this
 * district" a single row rather than a special case.
 */
enum RankScope: string
{
    use HasEnumHelpers;

    case Overall = 'overall';
    case Grade = 'grade';
    case School = 'school';
    case SubDistrict = 'sub_district';
    case District = 'district';
    case State = 'state';

    /**
     * The daily_student_stats column this scope groups by. Null for `overall`, which
     * groups by nothing - everyone is in one board.
     */
    public function column(): ?string
    {
        return match ($this) {
            self::Overall => null,
            self::Grade => 'student_grade_id',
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
            self::Grade => 'Class',
            self::School => 'School',
            self::SubDistrict => 'Sub district',
            self::District => 'District',
            self::State => 'State',
        };
    }
}
