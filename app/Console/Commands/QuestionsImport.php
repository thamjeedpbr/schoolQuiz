<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Import\QuestionImporter;
use Illuminate\Console\Command;

/**
 * Loads a batch of questions - how a set of past papers gets into the bank.
 *
 *   php artisan questions:import storage/app/lss-2024.xlsx
 *
 * Everything lands as a DRAFT unless the sheet says otherwise, so a bad batch
 * cannot reach students before somebody has looked at it.
 */
final class QuestionsImport extends Command
{
    protected $signature = 'questions:import
                            {file : path to an .xlsx or .csv}
                            {--errors=20 : how many bad rows to print}';

    protected $description = 'Import questions from a spreadsheet';

    public function handle(QuestionImporter $importer): int
    {
        $file = (string) $this->argument('file');

        $this->info("Reading {$file} …");

        $result = $importer->import($file);

        $this->info($result->summary());

        if ($result->total() > 0) {
            $this->comment('Imported questions are drafts. Publish them from the admin panel.');
        }

        if (! $result->hasErrors()) {
            return self::SUCCESS;
        }

        $limit = (int) $this->option('errors');

        $this->newLine();
        $this->warn(count($result->errors).' rows were skipped:');

        foreach (array_slice($result->errors, 0, $limit, preserve_keys: true) as $row => $reason) {
            $this->line("  row {$row}: {$reason}");
        }

        if (count($result->errors) > $limit) {
            $this->line('  … '.(count($result->errors) - $limit).' more.');
        }

        return self::SUCCESS;
    }
}
