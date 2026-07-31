<?php

declare(strict_types=1);

namespace App\Support\Import;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Reads an .xlsx or .csv into rows keyed by their header names.
 *
 * Headers are normalised (trimmed, lowercased, spaces to underscores) so a sheet
 * written by hand - "School Code", "school code", "SCHOOL_CODE" - all work. Real
 * spreadsheets from an education department are never formatted consistently.
 */
final class SpreadsheetReader
{
    /**
     * @return list<array{row: int, data: array<string, string|null>}>
     */
    public function read(string $path): array
    {
        if (! File::exists($path)) {
            throw new InvalidArgumentException("No such file: {$path}");
        }

        // An anonymous no-op import: we want the raw rows, not a mapped model.
        $sheets = Excel::toArray(new class {}, $path);
        $rows = $sheets[0] ?? [];

        if ($rows === []) {
            return [];
        }

        $headers = array_map($this->normaliseHeader(...), array_shift($rows));
        $result = [];

        foreach ($rows as $index => $row) {
            $data = [];

            foreach ($headers as $position => $header) {
                if ($header === '') {
                    continue;
                }

                $value = $row[$position] ?? null;

                // PhpSpreadsheet reads the literal words TRUE/FALSE as boolean
                // cells, and (string) false is "" - which silently deletes the
                // second option of every true/false question, the one type
                // guaranteed to contain those words. Put the words back.
                if (is_bool($value)) {
                    $value = $value ? 'True' : 'False';
                }

                $value = is_string($value) ? trim($value) : $value;

                $data[$header] = ($value === '' || $value === null) ? null : (string) $value;
            }

            // Skip blank lines rather than reporting them as errors - trailing empty
            // rows are normal in a hand-edited sheet.
            if (array_filter($data, static fn (?string $v): bool => $v !== null) === []) {
                continue;
            }

            // +2: one for the header row, one because spreadsheets count from 1.
            $result[] = ['row' => $index + 2, 'data' => $data];
        }

        return $result;
    }

    private function normaliseHeader(mixed $header): string
    {
        return str((string) $header)
            ->trim()
            ->lower()
            ->replace([' ', '-'], '_')
            ->replaceMatches('/[^a-z0-9_]/', '')
            ->value();
    }
}
