<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Import\SchoolImporter;
use Illuminate\Console\Command;

/**
 * Loads the school master list.
 *
 *   php artisan schools:import storage/app/schools.xlsx
 *
 * Re-running the same file updates rather than duplicates, so a corrected sheet
 * can simply be imported again.
 */
final class SchoolsImport extends Command
{
    protected $signature = 'schools:import
                            {file : path to an .xlsx or .csv}
                            {--errors=20 : how many bad rows to print}';

    protected $description = 'Import schools from a spreadsheet';

    public function handle(SchoolImporter $importer): int
    {
        $file = (string) $this->argument('file');

        $this->info("Reading {$file} …");

        $result = $importer->import($file);

        $this->info($result->summary());

        if (! $result->hasErrors()) {
            return self::SUCCESS;
        }

        // Named row by row: whoever prepared the sheet needs to know which lines to
        // fix, not just that "something" failed.
        $limit = (int) $this->option('errors');

        $this->newLine();
        $this->warn(count($result->errors).' rows were skipped:');

        foreach (array_slice($result->errors, 0, $limit, preserve_keys: true) as $row => $reason) {
            $this->line("  row {$row}: {$reason}");
        }

        if (count($result->errors) > $limit) {
            $this->line('  … '.(count($result->errors) - $limit).' more.');
        }

        // Partial success is still success: the good rows are in.
        return self::SUCCESS;
    }
}
