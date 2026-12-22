# Plan: separate exam tracks (LSS, USS, NMMS, PSC, CAT, …)

Status: **proposal — not built.** Decisions marked **[decide]** need an answer before
Phase 1 starts.

## The goal in one paragraph

Today there is one shared question bank, and the exam category (LSS / USS / NMMS) is a
label used mainly for rankings. The new rule: **each exam category is its own world.**
A student belongs to exactly one category, and everything learning-related — questions,
subjects, topics, levels/journey, question groups, daily quiz, banners, leaderboards —
belongs to one category and is never mixed with another. Geography (state, district,
sub-district, school), grades, accounts, plans and settings stay shared. Some
categories use classes (LSS, USS, NMMS); others do not (PSC, CAT).

In the admin panel, the administrator picks a **working category** at the top of every
screen (default: LSS). Every category-owned screen then shows and creates only that
category's data.

## What already exists (and helps)

| Piece | Today | Change needed |
|---|---|---|
| `exam_categories` + `exam_category_grade` | Data-driven, admin CRUD, `is_active`, `is_published` | Add "uses classes" flag |
| `students.exam_category_id` + `exam_category_locked` | Derived from class unless locked | Becomes the student's **chosen track**, always set |
| `questions.exam_category_id` | Nullable, a tag; feed ignores it | **Required**, feed filters on it |
| `question_responses.exam_category_id` | Stamped on every answer | None |
| `daily_student_stats` / `leaderboard_entries` | Already keyed by `exam_category_id` (0 = all) | Stop building/serving the `0` "all categories" board for students |
| `question_groups.exam_category_id` | Nullable | Required |
| subjects, topics, levels, banners, daily quizzes | No category | Add a category |

So rankings are about 80% done already. The work is mostly in the feed, taxonomy and
the admin panel.

## Core rules (go into CLAUDE.md once built)

1. **A student has exactly one exam category**, always set (`NOT NULL` after backfill).
   It is chosen, not derived. The class only *suggests* a default at registration
   (`ExamCategory::forGrade()`), it never moves the student afterwards.
2. **Every category-owned row has a non-null `exam_category_id`.** No "null = all
   categories". A question shared by two tracks is two rows (same idea as two mediums).
3. **A category either uses classes or does not** (`exam_categories.uses_grades`).
   - Uses classes: a student picks one of the classes ticked against the category; the
     "grade ≤ N" rule applies inside the category.
   - No classes (PSC, CAT): `students.grade_id` is null, questions have no class, the
     class filter is skipped, the **grade leaderboard scope is hidden**, and the class
     picker never shows.
4. **The feed filters on category first**: `questions.exam_category_id =
   student.exam_category_id`, then medium, class, level, etc. as today. This applies in
   `ServeQuestions::pool()`, `::revision()`, level replay, Fix-it Box,
   `ServeGroupQuestions`, daily quiz building and WhatsApp.
5. **Leaderboards are always per category.** The API ignores any `exam_category_id` a
   client sends and uses the student's own. The `0` (all categories) board stays for
   admin reports only.
6. **The admin working category is a session value**, not a URL parameter. A
   middleware resolves it (default: lowest `order` active category, i.e. LSS) and shares
   it with every view. Category-owned screens filter by it, and new records are created
   in it. Opening a record from another category by URL redirects/refuses rather than
   silently editing across categories.
7. **Colour and layout still never travel in the API.** A category may carry a name,
   short name and icon only (already the case).

## What is per-category and what is shared

| Per category | Shared by all |
|---|---|
| Questions (+ options, translations) | Accounts (`users`), students' personal details |
| Subjects, topics | States, districts, sub-districts, schools |
| Levels (journey) | Grades (the class list itself) |
| Question groups | Plans, prices, subscriptions **[decide]** |
| Daily quiz | Settings, WhatsApp, help desk, AI models |
| Home banners | Badges, daily rewards **[decide]** |
| Leaderboards, toppers | Admin users and roles |
| AI generation batches, imports | |

## Decisions needed before building

1. **[decided] A student can switch category, and progress is kept per category.**
   LSS points stay in LSS, PSC points stay in PSC; switching never carries anything
   across, and switching back finds the old progress intact. Needs a new
   `student_category_progress` table keyed `(student_id, exam_category_id)` holding
   points, level, coins-earned-from-answers, streak, totals and accuracy. Every read of
   `students.points_total` / `level` / `streak_*` / `total_*` moves to the row for the
   student's current category (the `students` columns become a cache of the current
   row, or are dropped). Retirement state (`student_question_states`) needs no change:
   questions never cross categories. Adds about a week, and touches `RecordAnswer`,
   level-up, streaks, badges and the rollup — each gets a "switching does not carry
   points" test.
2. **[decide] Subscriptions:** one plan unlocks all categories (recommended, no change),
   or plans sold per category?
3. **[decide] Badges and daily login rewards:** shared (recommended — they reward
   behaviour, not content) or per category?
4. **[decide] Subjects:** separate rows per category (recommended — "Maths" for LSS and
   for PSC are different things with different topics), or one subject row shared via a
   pivot?
5. **[decided] Existing data is all LSS.** Migration
   `2026_12_22_100000_default_everything_to_lss` puts every student, question, group,
   subject, topic, level, banner, daily quiz, answer and daily stat on LSS, ticks every
   class against LSS so new students land there too, and makes LSS the column default.

## Phased build

Each phase ships on its own, with tests, and leaves the app working.

### Phase 1 — Schema and backfill
- `exam_categories.uses_grades` (bool, default true). Seed PSC / CAT as inactive,
  `uses_grades = false`.
- Add `exam_category_id` (FK) to `subjects`, `topics` (via subject, but stored for
  indexing), `levels`, `banners`, `daily_quizzes`, `ai_generation_batches` (exists).
- Backfill: every null `exam_category_id` → LSS (or the category from
  `scopeForExamCategory`'s grade fallback for questions). Students: anyone with null
  gets `forGrade()` or LSS. Then make the columns `NOT NULL`.
- Unique keys that must widen: `subjects.code` → `(exam_category_id, code)`,
  `levels.level_number` → `(exam_category_id, level_number)`,
  `daily_quizzes (date, grade_id, medium)` → `(date, exam_category_id, grade_id, medium)`
  with `grade_id` as sentinel `0` for no-class categories (rule 7: no NULL in unique
  keys).
- Drop the derivation in `StudentObserver` (keep geography sync); `exam_category_locked`
  becomes meaningless — drop it in a later cleanup migration.

### Phase 2 — Feed and serving (the important one) — **built**
- One rule, `ExamCategory::narrow()` (scopes `Question::inExamCategory()` and
  `QuestionGroup::inExamCategory()`): a student's own category only. Until the
  column is `NOT NULL`, a row with no category belongs to the **default** category
  (lowest `order`, LSS) — never to every category.
- Applied in `ServeQuestions::pool()` (feed, level replay, Fix-it Box, WhatsApp
  questions) and `::revision()`, `ServeGroupQuestions`, the group listing and
  `show`, `ResolveDailyQuiz`, and the WhatsApp demo (default category).
- Daily quizzes are keyed `(date, exam_category_id, grade_id, medium)`.
- `RecordAnswer` refuses another category's question with `SERVE_EXPIRED`, even one
  served or answered wrongly before a switch.
- Tests: `tests/Feature/ExamCategoryIsolationTest.php`.
- Left for later: skipping the class filter for no-class categories needs
  `uses_grades` (Phase 1 item, not yet added — a student with no class already gets
  class-less questions only). `Question::scopeForExamCategory()` (the timed quiz's
  category picker) is now redundant — a student can only narrow to their own
  category — and goes in Phase 6 with the picker.

### Phase 3 — Taxonomy and content per category — **built**
- Subjects, topics, levels and banners carry `exam_category_id` and the
  `HasExamCategory` scope (`inExamCategory()`, same reading of null as the feed).
  A subject code and a level number are unique **within** a category.
- Levels: each category has its own ladder. `Level::forPoints()` / `nextAfter()`
  require the category; the journey, progress, level-up, badges' top level, level
  replay, the Fix-it Box and level pinning in the feed all read the student's own
  ladder. `RecalculateLevelCurve` runs one curve per category.
- Student reads: catalog subjects and timed-quiz subjects are the student's
  category's (`Question::availableTo()` now filters by category too); banners are
  the signed-in student's category's, else `?exam_category_id=`, else the default.
- Saves: `StoreQuestionRequest` (panel and MCP) refuses a subject, topic, level or
  set from another category. The Excel importer looks subjects, levels and sets
  up inside the row's category, and an unknown `exam` code is an error.
- Seeders key their levels and subjects to the default category.
- Tests: `tests/Feature/ExamCategoryContentTest.php`.
- Not done here: topics have no student API yet; a question group's own subject
  is not checked against the group's category (`SaveQuestionGroup`); the AI
  generation and admin forms still list every category's subjects (Phase 5, with
  the admin switcher).

### Phase 4 — Rankings — **built**
- Every board a student sees is their own category's: `GET /leaderboards`, `me/rank`,
  `me/certificate`, `me/top-ranks` and `toppers` read `ExamCategory::boardId()` of the
  student. `exam_category_id` in the query is still accepted from old builds, and ignored.
- `daily_student_stats` is keyed `(student, day, exam category, subject)`, so points stay
  in the category they were earned in even when a child switches mid-day (before, the
  next answer re-filed the whole day under the new category). `RollupDailyStats` and its
  rebuild both follow the new key.
- `quiz:rebuild-leaderboards` always builds every active category's main boards; subject
  boards are filed under the subject's category. (Phase 5 stopped building the
  category-`0` boards once the admin reports moved to the working category's.) `ArchiveToppers` already archived every board, so toppers are
  per category with no change.
- A rollup row with category `0` counts on the default category's boards.
- Tests: `tests/Feature/ExamCategoryRankingTest.php`.
- Not done here: hiding the `grade` scope for categories without classes waits for
  `uses_grades` (phase 6). `students.points_total`, level and streak are still one number
  per child - per-category progress (`student_category_progress`) is still to build.

### Phase 5 — Admin panel working-category switcher — **built**
- Sidebar dropdown "Working on" on every page (`POST admin/working-category`), kept in
  the session: `Support\AdminCategory::id()/current()`. Default category until chosen;
  one switched off since falls back to the default. Switching from a single record's
  page lands on the dashboard.
- Scoped to the working category: dashboard counts (questions, students, answers),
  questions (list, form lists, bulk add, bulk edit lists, import, import prompt, AI
  generation), subjects, topics, levels, question sets (list, form, question picker,
  attaching), banners, the students list, and the leaderboard, subject, school,
  question-quality and question-bank reports.
- `CrudController::inWorkingCategory()` switches a CRUD screen over: listing, opening,
  editing and deleting see only that category's rows (another's is a 404), and a new
  record is filed under it. Subject codes and level numbers are unique within it.
- A form shows its record's category as a fixed label (`<x-admin.exam-category>`):
  new records take the working category, existing ones keep their own - a question
  opened from a help desk ticket shows its own category's lists. Moving a question to
  another category is refused in bulk edit (`changes.exam_category_id` prohibited):
  its subject, topic, level and sets would all have to move with it.
- A set's subject must be its category's (`SaveQuestionGroup`, shared with MCP).
- Import: a row with a blank `exam` column goes into the working category.
- MCP: never reads the panel session. `list_lookups` tags every subject, topic, level
  and set with its `exam_category_id` and takes `exam_category_id` to list one
  category's; the `exam_category_id` field on questions says what it means. It stays
  optional (null = LSS) rather than required, so existing assistant prompts keep
  working. `create_topic` files a topic under its subject's category.
- The leaderboard rebuild no longer builds the category-`0` boards, which nothing reads.
- Tests: `tests/Feature/Admin/WorkingCategoryTest.php`.
- Not done here: the "Uses classes" toggle moves to phase 6 with the `uses_grades`
  column it needs. Help desk, subscriptions, schools and the rest stay unscoped by
  design. Daily quizzes have no admin screen.

### Phase 6 — Student API and registration — **built** (backend)
- `exam_categories.uses_grades` (default true), with a "Uses classes" switch on the
  admin category form. Switching it off clears the ticked classes, so no student is
  moved into the category by their class. PSC is seeded as a category without classes,
  switched off until it has content.
- `GET /catalog/exam-categories` carries `uses_grades` beside the ticked `grades`.
- Registration and `POST /students` take an optional `exam_category_id` (active and
  published). Chosen, it is saved locked. `grade_id` is required unless the chosen
  category has no classes, and must be one of the category's ticked classes. Left out,
  the class decides the category as before, so old app builds keep working. The rule is
  `Http\Requests\Concerns\ChoosesExamCategory`.
- `PATCH /students/{id}` uses the same check when the category or class changes:
  switching into a category the current class is not part of needs a class of it. A
  class already on record is kept when switching to a category without classes.
  Sending `exam_category_id: null` returns to automatic, as before.
- In a category without classes (`Student::classLimit()` is null) nothing served is
  limited by class: the feed pool, `Question::availableTo`, the sets list and opening a
  set, and the daily quiz. The daily quiz there is one set a day for the whole category:
  `daily_quizzes.grade_id` is nullable, and the unique key reads `grade_key` (the class,
  or 0), kept in step by the `DailyQuiz` model.
- There is no class leaderboard in a category without classes: the class scope resolves
  to 0, which the boards already answer with `SCOPE_NOT_AVAILABLE`, and toppers skip it.
- `ExamCategory::usesGrades()` is read through `Support\ExamCategoryCache` (the old
  `DefaultExamCategory`), one query per request for the default and the flags.
- Tests: `tests/Feature/ExamCategoryClassesTest.php`.
- Not done here: the WhatsApp sign-up still asks only for a class, so it signs families
  up to the class's category. The frontend (`../schoolQuiz-Frontend`, separate repo)
  needs a category picker first, a class picker only where `uses_grades`, and no class
  board where there is none. Points, level and streak are still one per student until
  per-category progress (decision 1) is built.

### Phase 7 — Docs and cleanup — **built**
- `CLAUDE.md` (the class rule now reads "same category, then grade ≤ N, or no class limit
  in a category without classes", and the must-never-delete tests cover content,
  class choice and the panel's working category), `docs/feed-engine.md`,
  `docs/ranking.md`, `docs/database.md`, `docs/daily-quiz.md`, `docs/api.md`,
  `docs/admin-panel.md`.
- `GET /feed/timed-options` lists only the student's own category, instead of asking
  every active category a question whose answer is always no. Still a list, for old builds.
- **Not dropped: `exam_category_locked`.** Phase 6 made it the record of a category the
  family chose - it keeps a PSC candidate on PSC when their school class changes, and
  `ResyncExamCategories` relies on it. Dropping it would put every chosen category back
  on automatic.

### Per-category progress (decision 1) — **built**
- `student_category_progress` parks a student's points, level, streak and totals for
  each category they have left. The counters on `students` stay the current category's,
  so every existing screen, badge and reward reads the right ones unchanged.
- `SwitchCategoryProgress`, run from `StudentObserver::updating` whenever
  `exam_category_id` changes: parks the old category's counters, loads the new one's
  (or a fresh start), re-reads the level from the new ladder, and deletes the loaded
  row so the current category never has two copies.
- `ResyncExamCategories` saves each moved student instead of a mass `UPDATE`, so an
  admin re-ticking classes carries progress too.
- `quiz:clear-questions --scores` empties the table, and re-derives the level on the
  student's own category's ladder.
- Coins stay with the child: they come from daily rewards, not answers. Badges already
  earned stay earned; badge progress reads the current category's counters.
- Tests: `tests/Feature/ExamCategoryProgressTest.php`.

### WhatsApp sign-up — **built**
- The chat and the form ask the exam only when more than one is open for sign-up, then
  only that exam's classes, and no class for an exam without classes. One exam open:
  nothing asked, the class decides (or the exam is filled in when it has no classes).
- The form's layout is versioned so a form set up at Meta before the exam dropdown keeps
  working; while it is the one there, sign-up that needs the question uses the chat.
  See `docs/whatsapp-assistant.md`.

### Still to build
- Frontend (`../schoolQuiz-Frontend`): category picker first, class picker only where
  `uses_grades`, no class board where there is none.

## Risks

- **Revision leak.** `ServeQuestions::revision()` is the path that leaked `is_general`
  before; it must get the category filter too, with its own test.
- **Unique-key migrations** on `subjects`, `levels`, `daily_quizzes` on a live DB —
  run in a maintenance window; backfill before tightening to `NOT NULL`.
- **Old app builds** still send `exam_category_id` to leaderboards and may not send it
  at registration — default to the class's category (LSS) so they keep working.
- **Points across categories** (decision 1): handled by swapping rather than by
  rewriting every read - `students.points_total` is always the current category's. The
  remaining risk is a bare `UPDATE students SET exam_category_id = …`, which skips the
  swap; `ResyncExamCategories` was the one, and now saves each student.

## Rough size

Phase 1–2: 3–4 days. Phase 3: 3 days. Phase 4: 1–2 days. Phase 5: 3–4 days.
Phase 6 backend: 1–2 days (frontend separate). Per-category progress (decision 1) adds
about a week.
