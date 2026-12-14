# Time zone: the app runs on India time

"Today" turns over at **midnight in India (IST, UTC+05:30)**. That one
boundary drives the daily quiz, daily leaderboards, streaks, the daily reward,
the lapsed-family daily allowance and the daily scoring cap - all of them read
it through `Support\PeriodKey`, and the SQL side reads it through
`DATE(answered_at)`, `whereDate()` and `NOW()`.

Until December 2026 the app ran on UTC, so the day turned over at 5:30 AM
India time and a child doing the daily quiz at 1 AM was still on "yesterday".

## How it is set

Two settings, which must always agree:

| Where | Value | Why |
|---|---|---|
| `config/app.php` → `timezone` | `Asia/Kolkata` | PHP's `now()`, Carbon, `PeriodKey`, the scheduler's clock times |
| `config/database.php` → `mysql.timezone` | `+05:30` | MySQL's session time zone: `NOW()`, `DATE()`, and how `TIMESTAMP` values are read and written |

Both are fixed in config, not read from `.env`, so a server cannot end up with
one and not the other. India has no daylight saving, so the fixed offset is
exact and MySQL needs no time zone tables loaded.

Every date-time column is a MySQL **`TIMESTAMP`**, which stores the moment in
UTC and converts it through the session time zone. So the moments stored are
unchanged by the switch; only how they are shown and which day they fall on
moved. The API sends instants with their offset - `+05:30` now, `+00:00`
before - so clients that parse the offset (the Nuxt app does) needed no
change. Never read a date by slicing the first ten characters of one.

`tests/Feature/IndiaDayBoundaryTest.php` pins all of this.

## What else moved with it

- **Scheduled jobs** run at their clock times in India time now - `01:00` is
  1 AM IST, just after the day closes, rather than 6:30 AM IST.
- **Subscription end dates** granted "until a date" end at 23:59:59 IST that day.
  Ones granted before the switch on a UTC server ended at 23:59:59 UTC, which
  is 05:29:59 IST the next morning - a few free hours, left as they are,
  because nothing records which end dates were typed and which were computed.
- **History is not rewritten.** Daily quizzes, reward claims and
  `last_activity_date` from before the switch keep the UTC-day dates they were
  given. Streaks carry on across the change.

## Deploying the switch

1. **Check the production MySQL time zone first:**

   ```sql
   select @@global.time_zone, @@system_time_zone;
   ```

   - `UTC` / `+00:00` (or `SYSTEM` with system `UTC`): stored times are right,
     **except admin schedules** (below). Step 3a.
   - `SYSTEM` with system `IST`, or `+05:30`: while the app wrote UTC
     wall-clock times, MySQL read them as IST, so every stored moment is
     5 h 30 min early - except admin schedules, which are right. Step 3b.

   *Admin schedules* are the panel's date-time fields - banner and question
   group `starts_at`/`ends_at`. Admins typed India times, and the UTC app wrote
   them as if they were UTC, so their error is the mirror image of everything
   else. `quiz:shift-timestamps` keeps them in
   `ShiftTimestamps::WALL_CLOCK_COLUMNS` and treats them separately.

2. **Deploy between 05:30 and 23:59 IST.** In that window the UTC date and
   the India date are the same, so nobody sees the day jump. Deployed between
   00:00 and 05:30 IST, "tomorrow" would start early and a class would get a
   second daily quiz that night.

3. Back up first (`php artisan backup:run`), check with `--dry-run`, and run
   the step exactly once - running it twice shifts twice.

   a. **UTC server** - move admin schedules back 5 h 30 min:

   ```bash
   php artisan quiz:shift-timestamps --wall-clock --dry-run
   php artisan quiz:shift-timestamps --wall-clock --force
   ```

   b. **IST server** - move every other `TIMESTAMP` column forward 5 h 30 min
   (admin schedules are left out on their own):

   ```bash
   php artisan quiz:shift-timestamps --dry-run
   php artisan quiz:shift-timestamps --force
   ```

4. **Rebuild what was counted by UTC day** - the daily rollup over its whole
   history, then the boards from it:

   ```bash
   php artisan quiz:repair-daily-stats --from=2000-01-01
   php artisan quiz:rebuild-leaderboards --subjects --categories
   ```

On switch day, answers from 00:00-05:30 IST count towards that day's allowance
and scoring cap, though under UTC they were the day before. It happens once.

## Local development

A Mac's MySQL (Herd) runs on the system time zone, which in India is IST - so
a local database built before the switch has the 5 h 30 min error from step 1.
Either `php artisan migrate:fresh --seed`, or step 3 then step 4.
