# Conventions — reusable building blocks

These exist so that no endpoint is written from scratch. Anything needed more than twice
becomes a trait, base class or Action. Follow them; do not invent a parallel style.

## 1. The response envelope

`app/Support/Http/ApiResponse.php` is used by `Api\V1\BaseController`, which **every**
controller extends. A controller never returns a raw array or `response()->json([...])`.

```php
protected function ok(mixed $data = null, ?string $message = null, int $code = 200): JsonResponse;
protected function created(mixed $data, ?string $message = null): JsonResponse;   // 201
protected function noContent(): JsonResponse;                                     // 204
protected function paginated(LengthAwarePaginator $p, string $resource): JsonResponse;
protected function fail(string $message, int $code = 400, array $errors = []): JsonResponse;
```

Three shapes, and only three — the app developers write one parser:

```jsonc
// success
{ "success": true, "message": "Answer recorded", "data": { … }, "meta": null }

// paginated — always these keys, never Laravel's raw links blob
{ "success": true, "message": null, "data": [ … ],
  "meta": { "current_page": 1, "per_page": 20, "total": 134, "last_page": 7 } }

// error
{ "success": false, "message": "Validation failed",
  "errors": { "email": ["…"] }, "error_code": "VALIDATION_ERROR" }
```

### Error mapping

`bootstrap/app.php` `withExceptions()` funnels **everything** into the error shape:

| Exception | Status | `error_code` |
|---|---|---|
| `ValidationException` | 422 | `VALIDATION_ERROR` |
| `AuthenticationException` | 401 | `UNAUTHENTICATED` |
| `AuthorizationException` | 403 | `FORBIDDEN` |
| `ModelNotFoundException`, `NotFoundHttpException` | 404 | `NOT_FOUND` |
| `MethodNotAllowedHttpException` | 405 | `METHOD_NOT_ALLOWED` |
| `InvalidQuery` (spatie/laravel-query-builder) | 400 | `INVALID_QUERY` |
| `TooManyRequestsHttpException` (and its `ThrottleRequestsException` subclass) | 429 | `TOO_MANY_REQUESTS` |
| anything else | 500 | `SERVER_ERROR` (logged; internals hidden in production) |

Business failures extend `App\Exceptions\DomainException` and carry their own code and
status, so the app can branch on a string instead of parsing prose:

`NO_QUESTIONS_AVAILABLE` · `QUESTION_ALREADY_ANSWERED` · `SERVE_EXPIRED` ·
`DAILY_LIMIT_REACHED` · `REWARD_ALREADY_CLAIMED` · `NO_STUDENT_SELECTED`

## 2. Serializers — `BaseApiResource`

Every resource extends it. Shared helpers, written once:

| Helper | Does |
|---|---|
| `tr($field)` | translatable JSON → single string for the request locale |
| `whenAdmin($field)` | raw `{"ml":…,"en":…}` on admin routes, resolved string elsewhere |
| `date($field)` | one ISO-8601 UTC format across the whole API |
| `media($collection)` | MediaLibrary URL, null-safe — one picture per question, collection `Question::IMAGE` |

**The safety-critical trio.** Answer leakage is prevented structurally — the feed resource
simply has no answer fields, so it cannot leak them by accident:

| Resource | Used by | Contains |
|---|---|---|
| `FeedQuestionResource` | `GET /feed/next` | body, options (no flags), media, difficulty |
| `AnsweredQuestionResource` | `POST /answers` | + correct option(s), explanation, points |

The admin panel is Blade and reads models directly, so there is no third resource.
Answer leakage is prevented structurally: `FeedQuestionResource` has no answer
fields, so it cannot leak them by accident.

Shared across many endpoints: `GradeResource`, `SubjectResource`, `TopicResource`,
`SchoolResource`, `ExamCategoryResource`, `StudentResource` (own account) and
`StudentSummaryResource` (how a student appears to others on a leaderboard - name and
avatar only, never contact details).

## 3. Sanitisers — `BaseFormRequest`

Every write request extends it, so sanitisation is central rather than copy-pasted.
`prepareForValidation()`:

- trims all strings, converts `""` → `null`
- lowercases email, reduces phone to digits
- **strips HTML/scripts from free text** via `Support\Sanitizer` — this matters because
  admins paste question text out of Word and PDFs
- normalises Malayalam to Unicode **NFC**, so `ml` strings search and compare reliably
- `failedValidation()` returns the JSON error envelope when the caller expects JSON,
  and an ordinary redirect-back-with-errors for the Blade admin panel

```php
Sanitizer::text($v);    // strip tags, collapse whitespace, NFC-normalise
Sanitizer::html($v);    // allow-list of safe inline tags, for the few rich fields
Sanitizer::slug($v);
Sanitizer::phone($v);   // digits only
Sanitizer::digits($v);
```

### Reusable rule objects — `app/Rules/`

| Rule | Used by |
|---|---|
| `ValidQuestionPayload` | question store **and** update — per-type payload shape |
| `ValidAnswerFormat` | `POST /answers` — per-type answer shape |

## 4. Model concerns — `app/Models/Concerns/`

| Trait | Gives |
|---|---|
| `HasTranslations` | the `Translatable` cast + `whereTranslation()` / `orderByTranslation()` scopes |
| `HasContentStatus` | `scopeServable()`, `activate()`, `deactivate()`, `archive()` |
| `HasActiveFlag` | `scopeActive()` for lookup tables |
| `HasOrdering` | `scopeOrdered()` and a reorder helper |
| `BaseModel` | `Model::shouldBeStrict()`, UTC dates, consistent casts |

## 5. Actions & Services

Business logic lives in single-purpose invokable Actions so the same code serves the
student API, admin tools, seeders, console commands and later phases.

- `ServeQuestions` — the feed selector ([feed-engine.md](feed-engine.md))
- `RecordAnswer` — grades, scores, updates state, updates every dependent record
- `Grading\GraderFactory` → `OptionGrader` (MCQ, true/false and image-identify, which
  differ only in how the app renders them), `MatchGrader`, `FillBlankGrader`, each
  implementing the `Grader` contract.
  **A sixth question type = one new class + one enum case. Nothing else changes.**
- `RecordAnswer` runs everything an answer causes in **one transaction**: the response
  row, question states, XP ledger, student counters, subject/topic progress, streak,
  level and badges. There is no event bus - this Action *is* the single path.
- `Ranking\LeaderboardBuilder` — one method for every board, parameterised by
  scope × period × subject × exam category
- `Scoring\PointsCalculator` — the single source of truth for points

## 6. Shared helpers, enums and routes

`app/Support/`: `Locale` (resolution order), `Sanitizer`, `CurrentStudent` (resolves
which child a token acts as), the `Translatable` cast, and `PeriodKey` — which produces `2026-07-28`, `2026-W31`, `2026-07`, `2026`, `ALL`
and is used by rollups, leaderboards, streaks and reward claims alike, so no two features
disagree about what "this week" means.

Backed enums in `app/Enums/` carry `label()`, `values()` and `options()`, and are the
single source of truth for every `type` / `status` / `difficulty` column, for
`Rule::enum()` validation, and for the admin panel's dropdowns.

`routes/api.php` is grouped by middleware stack: public, authenticated (account-level:
listing and switching students) and student-scoped. Administration lives in
`routes/web.php` under `/admin` and shares none of it.

## 7. Configuration

Nothing tunable is hard-coded. `config/quiz.php` holds points per difficulty, the daily
scored-answer cap, the review interval ladder, difficulty promotion thresholds, feed size,
review mix ratio and the serve grace window.
