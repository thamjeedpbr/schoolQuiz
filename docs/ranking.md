# Ranking & reporting

Rankings must cover **every scope × every period**, so they are never computed live from
`question_responses`. There are three layers:

```
question_responses  ──(incremental upsert on each scored answer)──▶  daily_student_stats
daily_student_stats    ──(scheduled window-function rebuild)─────────▶  leaderboard_entries
leaderboard_entries ──(when a period closes)──────────────────────▶  topper_awards
```

## Scopes and periods

| Scope | Grouped by |
|---|---|
| `overall` | everyone |
| `subject` | `subject_id` |
| `grade` | the student's class |
| `school` | `school_id` |
| `sub_district` | `sub_district_id` |
| `district` | `district_id` |
| `state` | `state_id` |

Periods: `daily`, `weekly`, `monthly`, `yearly`, `all_time`.

Each scope is kept per **exam category**, and can additionally be filtered by subject
and grade, so "LSS topper in Maths at this school this month" is one row, not a special
query. `subject_id = 0` means all subjects and `grade_id = 0` all grades — **`0`, never
`NULL`**, because MySQL unique indexes do not deduplicate NULLs. `exam_category_id = 0`
(every category together) is only built while no category exists.

A category **without classes** (PSC, CAT) has no `grade` board: the class scope resolves
to `0`, which the boards answer with `SCOPE_NOT_AVAILABLE`, `/me/rank` returns `null`
for it, and toppers skip it.

**Exam category is a filter, not a scope** - and for students it is not optional.
Every board a student is shown is **their own category's** (`ExamCategory::boardId()`):
`scope=overall` for an LSS child is the LSS board, `scope=district` the LSS board for
their district. The category comes from the student's token; an `exam_category_id` in the
query string is accepted from old app builds and ignored. The admin panel's reports show
the boards of the category it is working on. Category-`0` boards (every category
together) are built only while no category exists.

**Points stay in the category they were earned in.** A student's category is copied onto
the answer and onto `daily_student_stats` at answer time, and the rollup row is keyed by
it, so a child who switches category starts again on the new category's boards while
their old points stay on the old ones - even when the switch happens mid-day. A row with
category `0` (a student who had none) counts towards the default category's boards.

The student's own counters move the same way: `students.points_total`, `level` and the
streak are the current category's, and the others are parked in
`student_category_progress` until the student returns (`SwitchCategoryProgress`).

Period keys come from `Support\PeriodKey`, the single source of truth for what "this week"
means: `2026-07-28`, `2026-W31`, `2026-07`, `2026`, `ALL`.

## Layer 1 — `daily_student_stats`

The rollup fact table: one row per (student, date, exam category, subject), plus one per
(student, date, exam category) with `subject_id = 0` for all-subjects totals. It carries the student's school, sub-district,
district, state, grade **and exam category** denormalised, so every ranking scope is a
single-table `GROUP BY` with no joins.

Written by `Actions\RollupDailyStats` as an **incremental upsert on every scored answer**,
so the daily board is always live. The nightly `RepairDailyStats` command recomputes from
`question_responses` and reconciles — a test asserts the incremental total always equals
the full recomputation.

## Layer 2 — `leaderboard_entries`

Built by `Services\Ranking\LeaderboardBuilder` — **one** method covers every board. The
scope column becomes the `PARTITION BY`, so a single query ranks every school, or every
district, in one pass rather than one query per school:

```sql
INSERT INTO leaderboard_entries (…)
SELECT :scope, :scope_id, :subject_id, :grade_id, :period, :period_key,
       student_id, SUM(points), SUM(answered), SUM(correct),
       ROUND(SUM(correct) / NULLIF(SUM(answered),0) * 100, 2) AS accuracy,
       RANK() OVER (ORDER BY SUM(points) DESC, accuracy DESC, MIN(stat_date) ASC),
       NOW()
FROM daily_student_stats
WHERE stat_date BETWEEN :from AND :to
  AND subject_id = :subject_id
  AND (:scope_column = :scope_id OR :scope = 'overall')
GROUP BY student_id
ON DUPLICATE KEY UPDATE …
```

**Tie-break order: points → accuracy → who reached it first.** Ties share a rank and the
next place is skipped, which is what `RANK()` means — two students tied on 1st are
followed by 3rd, not 2nd.

Two details that are easy to get wrong and are covered by tests:

- The board is **deleted and rebuilt**, not upserted. A student who stops answering has to
  drop off, and an upsert-only pass would leave them there forever.
- A scoped board excludes students whose scope column is `0` — a student with no school is
  not "rank 1 of school 0".

`quiz:rebuild-leaderboards` builds a **bounded, reported set**: every scope × the chosen
periods for every active exam category (always - these are the boards students and the
admin reports see), plus per-subject boards behind
`--subjects`, each filed under its subject's category. `--categories` is accepted and
no longer needed. The full product of scope × subject × category × class
runs to thousands of boards nobody asks for, so what was skipped is printed rather than
silently omitted — a missing board and an empty board look identical otherwise.

### How fresh a board is - set in the panel

The boards are rebuilt in three groups (`Enums\LeaderboardRefreshGroup`), each on an
interval an administrator picks under **System → Settings → Leaderboards**:

| Group | Builds | Default |
|---|---|---|
| `today` | today, main boards and one per exam category (a few cheap queries) | every 10 minutes |
| `today_detail` | today, per subject (~10× the work) | every 30 minutes |
| `longer` | week, month, year, all time - main, subject and category boards | nightly, 01:15 |

The choices are `LeaderboardRefresher::INTERVALS` - 1, 5, 10, 15, 30 minutes, 1, 3, 6
or 12 hours, or nightly (stored as `0`). **"Every minute" is the live option**: the
scheduler fires once a minute, so that is the freshest a board can be. Ranks are
never computed on read - see below for why.

The scheduler runs `quiz:refresh-leaderboards <group>` **every minute, once per
group, in the background**; the command exits at once unless the group is due, so a
slow all-time rebuild never holds up today's board. `leaderboard_refreshes` records
each group's last rebuild (`built_at`, board and row counts, duration); the panel shows
it and has a **Refresh now** button per group, which sets `requested_at` so the next
minute rebuilds it. Due means: never built, refresh requested, the interval has passed
(counted in whole minutes), or - for nightly - past today's 01:15 and not built since.

Every board tells the client when it is as of. `GET /leaderboards` adds
`meta.updated_at` and `meta.next_update_at` (ISO 8601, IST); `GET /me/rank` adds the
same two keys to `data`. They come from the group the board belongs to
(`LeaderboardRefreshGroup::forBoard`). The apps show "Updated 5 minutes ago · next
update in 5 minutes" from them. Null `updated_at` means not built on this schedule
yet; null `next_update_at` means due now.

`quiz:rebuild-leaderboards` is still there for rebuilding by hand; it does not move
`updated_at`.

Other scheduled jobs that touch ranking:

| Job | Cadence |
|---|---|
| `quiz:archive-toppers` | when a period closes |
| `quiz:repair-daily-stats` | nightly, 01:00 |
| `quiz:release-stale-serves` | every 15 minutes |

**Today's per-subject boards are a group of their own** for a reason: the `today`
group builds only the main and exam boards, and the longer group covers every period
*except* daily. Without `today_detail`, "today's Maths board" is built by nothing at
all and sits frozen - which looks identical to a quiet day on the board.

**Today's exam boards ride with the main boards**, not the subject boards. The app
always shows a child their own exam's board while the panel's report defaults to the
all-exams board; if the exam boards refreshed on the slower subject interval, the app
and the panel would show different "today" for up to half an hour.

Because the read path never computes, **a board that is not built does not exist**.
That is the trade the whole design makes: sub-millisecond reads, in exchange for
every board a screen offers needing a scheduled job behind it.

## Layer 3 — `topper_awards`

When a period closes, the top N of each (scope, exam category, subject, grade, period) is copied into
`topper_awards` with an optional badge. Leaderboard rows can be rebuilt freely afterwards;
"March's district topper in Maths" stays correct forever.

`quiz:archive-toppers` rebuilds the closed period's boards before copying them: the
scheduled refresh only builds the period in progress, so its last pass misses the final
answers. Tied students each get an award at their shared place, and a place with no points
earns none. Running it again with `--date=` inside a closed period corrects that period.

## Student-facing endpoints

```
GET /api/v1/leaderboards?scope=school&period=monthly&subject_id=&grade_id=
GET /api/v1/toppers?scope=district&period=monthly
GET /api/v1/me/rank?period=weekly&subject_id=
```

A board lists the top `quiz.ranking.board_size` (10) places and nothing more — no second
page, whatever `page` asks for (`per_page` may only ask for fewer), and `/toppers` is held to the same size. A
child below those places gets their own row in `meta.me` (the row shape, `is_me` true) to
show under the list; inside them, or not on the board at all, `meta.me` is null.
`meta.out_of` is the size of the whole board.

`/me/rank` returns the student's rank in **every** scope for that period in one call —
class, school, sub-district, district, state, overall, and per subject — so the app's
profile screen is a single request rather than seven.

## Reports

Admin reports (and, in Phase 5, teacher and parent dashboards) read only from
`daily_student_stats`, `student_subject_progress` and the cached counters on `questions`. They
never scan `question_responses`.

| Endpoint | Answers |
|---|---|
| `/admin/reports/students` | per-student activity, accuracy, points, rank |
| `/admin/reports/subjects` | subject-wise participation and difficulty |
| `/admin/reports/schools` | school totals and averages |
| `/admin/reports/districts` | district and sub-district totals |
| `/admin/reports/toppers` | daily / weekly / monthly / yearly toppers by any scope |
| `/admin/reports/question-quality` | questions almost everyone gets wrong — usually mis-tagged difficulty or a bad answer key |
