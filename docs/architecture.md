# Architecture

Laravel 13, PHP 8.4, MySQL 8.0. Two front doors, deliberately separate:

- **`/api/v1`** — the student API. Sanctum bearer tokens, JSON envelope, consumed by the
  Flutter app.
- **`/admin`** — the administration panel. Server-rendered Blade, session auth, Tailwind
  via Vite. No admin package, no SPA.

They share models, Actions and validation, and nothing else. There are no admin endpoints
on the API.

## Layers

```
Route  →  Middleware  →  FormRequest (validate + sanitise)
       →  Controller (thin)  →  Action / Service (all business logic)
       →  Model  →  API Resource (serialise + resolve language)  →  ApiResponse envelope
```

A controller may only: authorise, hand the validated data to an Action, and wrap the
result in a Resource. If a controller contains an `if` about business rules, that logic
belongs in an Action.

## Folder layout

```
app/
  Actions/            ServeQuestions, RecordAnswer, UpdateProgress, UpdateStreak,
                      ScheduleReview, RecalculateLevel, EvaluateBadges,
                      ClaimDailyReward, RollupDailyStats, SaveQuestion,
                      RegisterStudent, IssueStudentToken,
                      SendPasswordResetCode, ResetPassword
  Services/
    Feed/             selection strategy + fallback ladder
    Grading/          Grader contract + one grader per question type
    Ranking/          LeaderboardBuilder
    Scoring/          PointsCalculator
    Reports/          report query objects
    Import/           SchoolImporter, QuestionImporter
  Enums/              QuestionType, Difficulty, ContentStatus, QuestionStateStatus,
                      RankScope, RankPeriod, RewardType, Medium, UserStatus
  Models/             + Models/Concerns/ (shared traits)
  Http/
    Controllers/Api/V1/         public + student endpoints
    Controllers/Admin/          Blade admin panel (session auth)
    Requests/                   all extend BaseFormRequest
    Resources/                  all extend BaseApiResource
    Middleware/                 ResolveLocale, EnsureStudent
  Observers/          StudentObserver (geo + exam category derivation)
  Policies/ Events/ Listeners/ Jobs/ Rules/
  Support/            ApiResponse, Sanitizer, Translatable, Locale, PeriodKey,
                      CurrentStudent (resolves the token's student)
  Console/Commands/   SchoolsImport, RebuildLeaderboards, RepairDailyStats,
                      ArchiveToppers, ReleaseStaleServes
config/quiz.php       every tunable value
docs/
```

## Server authority

The client is never trusted for anything that affects a score or a ranking:

- **Grading** happens in `Services/Grading`, from `question_options` / `questions.payload`.
- **Timing** is measured server-side between serve and answer; the client-supplied
  `time_taken_ms` is stored for analytics only and clamped to the server window.
- **Difficulty progression** is computed from `user_subject_progress`, not requested.
- **Repeat suppression** is decided by `student_question_states`, not by the client
  telling us what it has already seen.
- **Which student a request acts as** comes from the access token, never from a header
  or request body — see [accounts-and-students.md](accounts-and-students.md).
- **Correct answers and explanations** exist in exactly one response — the one returned
  after an answer is committed.

## Bilingual content

Translatable fields are JSON columns shaped `{"ml": "...", "en": "..."}`, cast by
`Support\Translatable`. Resolution happens **only in API Resources**, in this order:

1. `Accept-Language` header (`ml` / `en`)
2. the authenticated user's `medium_preference`
3. fallback `ml`

Admin endpoints return the raw JSON object so both languages can be edited.

**This applies to interface labels only** — class names, subject names, topic names, exam
category names. Adding a third language for those needs no migration, only a new key.

**Questions are different.** A question is written in one medium and stored as plain text;
the Malayalam and English versions of a question are *separate rows*, linked by
`translation_group_id`. Real LSS/USS papers arrive that way, and it means a question can go
live in one language without waiting for the other to be written. A student is served only
questions matching their `medium_preference`.

**Schools are also different:** `name_en` / `name_ml` are real indexed columns, because both
are searched (FULLTEXT) and sorted directly by the registration dropdown.

## Packages

| Package | Why |
|---|---|
| `laravel/sanctum` | token auth for the Flutter app |
| `spatie/laravel-permission` | roles: student, teacher, parent, content_editor, admin, super_admin |
| `spatie/laravel-medialibrary` | one picture per question, uploaded from the admin form |
| `spatie/laravel-query-builder` | list filtering, sorting and includes, driven by each model's `$filterable` declaration via `Support\Http\BuildsListQueries` |
| `maatwebsite/excel` | `schools:import` and `questions:import`, both with row-level error reporting |
| `spatie/laravel-backup` | nightly DB + uploads to two independent buckets; `backup:monitor` mails when a copy is missing |
| `knuckleswtf/scribe` | generates `public/docs` — browsable docs, OpenAPI 3 spec and a Postman collection — from the routes themselves |
| `pestphp/pest`, `larastan` | tests and static analysis |

## Infrastructure notes

- MySQL database `school_quiz`, `utf8mb4_unicode_ci` — required for Malayalam text.
- **Redis is not installed.** Queue and cache run on the `database` driver. Phase 3
  (live multiplayer, Reverb) will require Redis.
- Scheduled work: leaderboard rebuilds, stale-serve release, daily-stats repair, topper
  archival. See [ranking.md](ranking.md).
