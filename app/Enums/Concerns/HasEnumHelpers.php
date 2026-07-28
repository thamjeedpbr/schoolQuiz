<?php

declare(strict_types=1);

namespace App\Enums\Concerns;

/**
 * Shared helpers for every backed enum. Enums are the single source of truth for
 * their column, for Rule::enum() validation and for GET /admin/enums.
 */
trait HasEnumHelpers
{
    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /**
     * value => human label, ready for an admin dropdown.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        $options = [];

        foreach (self::cases() as $case) {
            $options[$case->value] = $case->label();
        }

        return $options;
    }

    public function label(): string
    {
        return str($this->value)->replace('_', ' ')->title()->value();
    }
}
