<?php

declare(strict_types=1);

namespace App\Support\Import;

/**
 * The outcome of importing a spreadsheet.
 *
 * Errors are collected per row rather than thrown, because a single bad row in a
 * file of several thousand must not abort the other 2,999 - and whoever prepared
 * the sheet needs to know exactly which lines to fix.
 */
final class ImportResult
{
    public int $created = 0;

    public int $updated = 0;

    public int $skipped = 0;

    /** @var array<int, string> row number => what was wrong */
    public array $errors = [];

    public function fail(int $row, string $reason): void
    {
        $this->errors[$row] = $reason;
        $this->skipped++;
    }

    public function total(): int
    {
        return $this->created + $this->updated;
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    public function summary(): string
    {
        return sprintf(
            '%d created, %d updated, %d skipped.',
            $this->created,
            $this->updated,
            $this->skipped,
        );
    }
}
