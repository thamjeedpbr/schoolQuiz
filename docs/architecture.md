# Architecture

Laravel 13, PHP 8.4, MySQL 9.3. API-only — no Blade views, no admin package. Everything is
exposed under `/api/v1`.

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
  Actions/            ServeQuestions, RecordAnswer, AwardPoints, AwardXp, UpdateStreak,
                      UpdateSubjectProgress, AdvanceDifficulty, ScheduleReview,
                      EvaluateBadges, ClaimDailyReward, RollupDailyStats
  Services/
    Feed/             selection strategy + fallback ladder
    Grading/          Grader contract + one grader per question type
    Ranking/          LeaderboardBuilder, TopperArchiver
    Scoring/          PointsCalculator
    Reports/          report query objects
  Enums/              QuestionType, Difficulty, ContentStatus, QuestionStateStatus,
                      RankScope, RankPeriod, RewardType, SchoolCategory, SchoolManagement
  Models/             + Models/Concerns/ (shared traits)
  Http/
    Controllers/Api/V1/         public + student endpoints
    Controllers/Api/V1/Admin/   admin endpoints
    Requests/                   all extend BaseFormRequest
    Resources/                  all extend BaseApiResource
    Middleware/                 ResolveLocale, EnsureStudent
  Observers/          UserObserver (geo denormalisation)
  Policies/ Events/ Listeners/ Jobs/ Rules/
  Support/            ApiResponse, Sanitizer, Translatable, Locale, PeriodKey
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
- **Repeat suppression** is decided by `user_question_states`, not by the client telling
  us what it has already seen.
- **Correct answers and explanations** exist in exactly one response — the one returned
  after an answer is committed.

## Bilingual content

Translatable fields are JSON columns shaped `{"ml": "...", "en": "..."}`, cast by
`Support\Translatable`. Resolution happens **only in API Resources**, in this order:

1. `Accept-Language` header (`ml` / `en`)
2. the authenticated user's `medium_preference`
3. fallback `ml`

Admin endpoints return the raw JSON object so both languages can be edited.

**Exception:** `schools.name_en` / `schools.name_ml` are real indexed columns, because
both are searched (FULLTEXT) and sorted directly by the registration dropdown.

Adding a third language in a later phase requires no migration — only a new key.

## Packages

| Package | Why |
|---|---|
| `laravel/sanctum` | token auth for the Flutter app |
| `spatie/laravel-permission` | roles: student, teacher, parent, content_editor, admin, super_admin |
| `spatie/laravel-medialibrary` | question and option images/audio |
| `spatie/laravel-query-builder` | uniform filtering/sorting/includes on list endpoints |
| `maatwebsite/excel` | school master import, bulk question import |
| `knuckleswtf/scribe` | OpenAPI + HTML docs at `/docs` for app developers |
| `pestphp/pest`, `larastan` | tests and static analysis |

## Infrastructure notes

- MySQL database `school_quiz`, `utf8mb4_unicode_ci` — required for Malayalam text.
- **Redis is not installed.** Queue and cache run on the `database` driver. Phase 3
  (live multiplayer, Reverb) will require Redis.
- Scheduled work: leaderboard rebuilds, stale-serve release, daily-stats repair, topper
  archival. See [ranking.md](ranking.md).
