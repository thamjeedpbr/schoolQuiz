<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off repair for the move from UTC to India time - run ONLY on a database
 * whose MySQL server was itself on India time while the app was on UTC.
 *
 * Every column is a TIMESTAMP, which MySQL stores as UTC and converts through
 * the connection's time zone. On a server whose time zone was UTC, the app's
 * UTC strings were stored as the right moments and nothing needs doing. On a
 * server on IST (a Mac, or a host set to India time), "10:00" in UTC was read
 * as 10:00 IST - so every stored moment is 5 h 30 min early. This adds the
 * missing offset to every TIMESTAMP column, in one transaction.
 *
 * Admin schedules are the exception. The panel's date-time fields take India
 * wall-clock times, and under the UTC app they were written as if they were
 * UTC - so on an IST server they landed as the right moment, and on a UTC
 * server 5 h 30 min late. The default run leaves them alone; --wall-clock
 * shifts only them, back by --minutes, for the UTC-server case.
 *
 * Running it twice shifts twice. It refuses to run without --force, and
 * --dry-run lists what it would touch. See docs/timezone.md.
 */
final class ShiftTimestamps extends Command
{
    protected $signature = 'quiz:shift-timestamps
                            {--minutes=330 : minutes to add to every TIMESTAMP column}
                            {--wall-clock : shift only the admin-entered schedule columns, back by --minutes}
                            {--dry-run : list the columns and row counts only}
                            {--force : really write}';

    protected $description = 'Add a fixed offset to every TIMESTAMP column (one-off UTC -> IST repair)';

    /**
     * Columns an admin types as India wall-clock time (datetime-local fields),
     * as "table.column". Their error runs the other way from everything else.
     */
    public const WALL_CLOCK_COLUMNS = [
        'banners.starts_at',
        'banners.ends_at',
        'question_groups.starts_at',
        'question_groups.ends_at',
    ];

    public function handle(): int
    {
        $wallClock = (bool) $this->option('wall-clock');
        $minutes = (int) $this->option('minutes') * ($wallClock ? -1 : 1);

        /** @var list<object{t: string, c: string}> $all */
        $all = DB::select(
            "select table_name as t, column_name as c from information_schema.columns
             where table_schema = database() and data_type = 'timestamp'
             order by table_name, column_name",
        );

        $columns = array_values(array_filter(
            $all,
            fn (object $column): bool => in_array($column->t.'.'.$column->c, self::WALL_CLOCK_COLUMNS, true) === $wallClock,
        ));

        $rows = [];

        foreach ($columns as $column) {
            $rows[] = [
                $column->t,
                $column->c,
                DB::table($column->t)->whereNotNull($column->c)->count(),
            ];
        }

        $this->table(['Table', 'Column', 'Rows with a value'], $rows);

        if ($this->option('dry-run')) {
            $this->info(sprintf('Dry run: would add %+d minutes to %d columns.', $minutes, count($columns)));

            return self::SUCCESS;
        }

        if (! $this->option('force')) {
            $this->error('Nothing written. This shifts every saved time and must run exactly once - pass --force.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($columns, $minutes): void {
            foreach ($columns as $column) {
                DB::table($column->t)
                    ->whereNotNull($column->c)
                    ->update([
                        $column->c => DB::raw(sprintf('`%s` + interval %d minute', $column->c, $minutes)),
                    ]);
            }
        });

        $this->info(sprintf('Added %+d minutes to %d columns.', $minutes, count($columns)));

        return self::SUCCESS;
    }
}
