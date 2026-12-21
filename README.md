# School Quiz

A gamified practice app for Kerala school students in Classes 1–10, aimed at the
**LSS (Class 4)** and **USS (Class 7)** scholarship exams — renamed **CM Kids
Scholarship** from 2026.

This repository is the Laravel backend. It has two front doors, deliberately separate:

| | What it is | Auth |
|---|---|---|
| **`/api/v1`** | The student API, consumed by a Flutter app built elsewhere | Sanctum bearer tokens |
| **`/admin`** | The administration panel, server-rendered Blade | Session |

They share models, Actions and validation, and nothing else. **There are no admin
endpoints on the API.**

---

## The three things to understand first

### 1. There are no quizzes

No quiz, level, paper or attempt entity exists. There is **one question bank** and a
continuous feed:

- Questions are tagged `class + subject + difficulty + type + status`.
- A student in class *N* is served questions from **every class up to N**.
- The feed hands out **one question at a time**. The student answers, sees the
  result, then asks for the next.
- Answered **correctly → retired, never served to that student again**.
- Answered **wrongly → comes back later** on a spaced ladder until it is right.
- Every answer feeds points, levels, badges and rankings across seven scopes and five
  periods.

### 2. An account is not a student

One login (`users`) holds one or more `students`. **Everything about learning belongs
to the student** — class, school, medium, exam category, answers, points, streaks,
badges and every ranking. The account holds credentials and nothing else.

Which student a request acts as comes from the **token**, never from a header or a
request body. That is what makes it impossible for one child's credential to touch a
sibling's data.

### 3. The answer never travels with the question

`GET /feed/next` cannot contain `is_correct`, the correct option or the explanation —
not by convention, but because it is serialised by `FeedQuestionResource`, which has
no field to put them in. They appear only in the response to `POST /answers`, after
the student has committed.

---

## Getting it running

Requirements: PHP 8.4, Composer, MySQL 8, Node 20, and [Herd](https://herd.laravel.com)
(or any local server). Redis is **not** required — queue and cache use the `database`
driver.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Create the database — the collation matters, Malayalam will not survive `latin1`:

```bash
mysql -e "CREATE DATABASE school_quiz CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
```

Then:

```bash
php artisan migrate --seed
npm run build
```

Served by Herd at `http://schoolquiz.test`.

### Demo data

The baseline seed gives you a taxonomy, geography, a handful of real questions and one
administrator. To get something that looks like a running product — families, schools,
ten days of answers, populated leaderboards and a full inbox:

```bash
php artisan db:seed --class=DemoSeeder
```

It answers questions through the same `ServeQuestions` / `RecordAnswer` path the API
uses, so the streaks, badges, levels and rankings it produces are the ones the real
code produces — not a fixture that happens to look plausible. It prints the accounts
it created; the password is `demo1234`.

One of the demo students has **no school**, on purpose: they must appear on the
overall and class boards and on none of the geographic ones.

### Signing in

| | Where | Credentials |
|---|---|---|
| Admin panel | `/admin` | `admin@schoolquiz.test` / `admin1234` |
| API | `POST /api/v1/auth/login` | any demo account / `demo1234` |

Change the administrator password before this is reachable from anywhere real —
`ADMIN_EMAIL` and `ADMIN_PASSWORD` in `.env`.

---

## For the app developers

Generated API documentation, an OpenAPI 3 spec and a Postman collection live in
`public/docs` and are committed, so you can read them without a PHP environment:

- **`http://schoolquiz.test/docs`** — browsable, with request examples
- `public/docs/openapi.yaml`
- `public/docs/collection.json` — import straight into Postman

Regenerate after changing routes:

```bash
php artisan scribe:generate
```

### The response envelope

Three shapes, and only three:

```jsonc
{ "success": true,  "message": "Answer recorded", "data": { }, "meta": null }

{ "success": true,  "data": [ ],
  "meta": { "current_page": 1, "per_page": 20, "total": 134, "last_page": 7 } }

{ "success": false, "message": "Validation failed",
  "errors": { "email": ["..."] }, "error_code": "VALIDATION_ERROR" }
```

**Branch on `error_code`, never on the message text.** The codes are stable; the
prose is not. `NO_QUESTIONS_AVAILABLE`, `QUESTION_ALREADY_ANSWERED`, `SERVE_EXPIRED`,
`DAILY_LIMIT_REACHED`, `NO_STUDENT_SELECTED`, `INVALID_RESET_CODE` and
`TOO_MANY_REQUESTS` are the ones worth handling explicitly.

### The loop, end to end

```
POST /api/v1/auth/login          → token (already bound to the default child)
GET  /api/v1/feed/next           → one question, no answer in it
POST /api/v1/answers             → correct/wrong, explanation, points, badges
GET  /api/v1/feed/next           → the next one
```

A parent with several children calls `GET /students`, then
`POST /students/{id}/token` to switch. An account-level token hitting an endpoint
that acts for a child returns `NO_STUDENT_SELECTED`.

---

## Everyday commands

```bash
php artisan test                       # Pest - the primary gate
vendor/bin/phpstan analyse --memory-limit=1G   # Larastan level 6, must stay clean
php artisan migrate:fresh --seed       # rebuild the database
npm run build                          # admin panel styles
php artisan scribe:generate            # regenerate the API docs
```

Bulk import:

```bash
php artisan schools:import storage/app/schools.xlsx
php artisan questions:import storage/app/lss-2024.xlsx
```

Header names are matched loosely, and a bad row is reported by line number and
skipped rather than aborting the file. Imported questions always land as **drafts**.

No API key? **Import from Excel → Build a prompt** writes a prompt for ChatGPT or
Gemini whose answer pastes straight into the import sheet.

AI generation (**Content → Questions → Generate with AI**) runs on the queue, so a
worker must be processing jobs wherever batches are generated. Database driver, no
Horizon, no Redis.

### Running the worker

**In production (shared hosting) the worker is scheduled**, in `routes/console.php`,
and needs nothing beyond the single cron entry the scheduler already requires:

```php
Schedule::command('queue:work --stop-when-empty --max-time=55')
    ->everyMinute()
    ->withoutOverlapping(20);
```

`--stop-when-empty` is what makes it safe to schedule: the worker drains what is
waiting and exits, rather than running forever. Scheduling a bare `queue:work` would
start a fresh immortal worker every minute until the server fell over.

**On a VPS, delete that entry** and run a supervised daemon instead — running both
means two workers competing for the same jobs:

```ini
[program:schoolquiz-worker]
command=php /var/www/schoolQuiz/artisan queue:work --sleep=3 --tries=1 --max-time=3600
autostart=true
autorestart=true
stopwaitsecs=960     ; above the job timeout, so a deploy cannot kill a batch mid-run
user=www-data
numprocs=1
```

Locally, `php artisan queue:work` in a second terminal is enough.

### Two settings that must not drift

- **`DB_QUEUE_RETRY_AFTER` (960) must stay above the longest job timeout** (900s for
  `GenerateAiQuestions`). `retry_after` is when the queue stops waiting and offers a
  reserved job to somebody else: set below the job's timeout, a batch still calling an
  AI provider at 91 seconds is handed to a second worker, which marks it failed while
  the first is still working. A single worker hides this, because a busy worker never
  polls — which is why it survives development. A test asserts the relationship.
- **`withoutOverlapping(20)`, not the default.** The default lock lasts 24 hours; an
  ungraceful kill while a generation batch holds it would silently stop the queue
  until tomorrow.

**Shared-hosting caveat:** many hosts reap long-running CLI processes. A 50-question
batch can run for minutes, and if the host kills it the batch lands in `failed` with
whatever was generated up to that point discarded. If that happens, lower
`AI_MAX_COUNT` so a batch finishes well inside the host's limit — several small
batches are equivalent, and each one a human reviews separately anyway.

Models and their API keys are registered from the generate screen's **AI models** card (admin only,
keys encrypted at rest). Details: [`docs/ai-generation.md`](docs/ai-generation.md).

Scheduled work:

```bash
php artisan quiz:rebuild-leaderboards --period=daily
php artisan quiz:repair-daily-stats
php artisan quiz:archive-toppers --period=monthly
php artisan quiz:release-stale-serves
php artisan backup:run                    # nightly at 03:15; backup:clean and backup:monitor bracket it
```

Backups (spatie/laravel-backup) hold the **database dump and the uploaded files** —
the code lives in git. They are written to every disk in `BACKUP_DESTINATION_DISKS`;
production names two independent S3-compatible buckets so one provider's bad day
does not touch both copies. `backup:monitor` runs each morning and mails
`BACKUP_NOTIFICATION_EMAIL` if a fresh backup is missing from either bucket — a
backup job that fails silently is indistinguishable from one that works, right up
until the day it matters.

---

## Layout

```
app/
  Actions/       one invokable class per operation (ServeQuestions, RecordAnswer, ...)
  Services/      Feed/, Grading/, Ranking/, Scoring/, Reports/, Import/
  Enums/         backed enums - the source of truth for every type/status column
  Http/Controllers/Api/V1/     student + public endpoints
  Http/Controllers/Admin/      the Blade panel
  Http/Requests/               all extend BaseFormRequest (sanitisation lives there)
  Http/Resources/              all extend BaseApiResource
  Notifications/               badge earned, level up, password reset code
  Support/                     ApiResponse, Sanitizer, Translatable, Locale, PeriodKey
config/quiz.php  every tunable knob - points, caps, review ladder, feed size
docs/            design documentation
```

## Documentation

Start with [`docs/architecture.md`](docs/architecture.md). Then, by subject:

| | |
|---|---|
| [`docs/accounts-and-students.md`](docs/accounts-and-students.md) | one login, many children |
| [`docs/feed-engine.md`](docs/feed-engine.md) | how the next question is chosen |
| [`docs/scoring-and-gamification.md`](docs/scoring-and-gamification.md) | points, levels, badges |
| [`docs/ranking.md`](docs/ranking.md) | the three-layer ranking pipeline |
| [`docs/database.md`](docs/database.md) | every table |
| [`docs/api.md`](docs/api.md) | the endpoint surface |
| [`docs/admin-panel.md`](docs/admin-panel.md) | the Blade panel |
| [`docs/ai-generation.md`](docs/ai-generation.md) | generating questions with AI |
| [`docs/conventions.md`](docs/conventions.md) | how to add things without drift |

## Before production

Local defaults are deliberately permissive. Deploying without changing these is the
main way this app becomes insecure or slow:

| Setting | Local | Production |
|---|---|---|
| `APP_DEBUG` | `true` | **`false`** — with debug on, an unhandled error prints internals |
| `APP_ENV` | `local` | `production` — also turns on strict-mode-off and caching behaviour |
| `CORS_ALLOWED_ORIGINS` | `*` | the real frontend origin, e.g. `https://schoolquiz.in` |
| `ADMIN_PASSWORD` | `admin1234` | a real one, before `/admin` is reachable |
| `SESSION_SECURE_COOKIE` | unset | `true` — admin cookies over HTTPS only |
| `CACHE_STORE` / `QUEUE_CONNECTION` | `database` | `redis` — the **rate limiter runs on the cache store**, so on the database driver every request costs extra MySQL queries |
| `SANCTUM_TOKEN_EXPIRATION_MINUTES` | 129600 (90 days) | keep or tighten |
| `BACKUP_DESTINATION_DISKS` | `local` | `backup_primary,backup_secondary` — plus the two buckets' credentials, see `.env.example` |

And run once per deploy: `php artisan config:cache && php artisan route:cache`.

The one scale point to know: the feed picks randomly **within a difficulty band**
using `ORDER BY RAND()`. Fine to roughly 100k questions; past that, swap the strategy
in `ServeQuestions` for a random-offset pick — the query shape is isolated there on
purpose.

## Not built yet

Do not assume these exist because `docs/` mentions them:

- SMS delivery — password reset reaches accounts with an **email address** only.
  Phone-only accounts are reset by an administrator until a gateway is wired.
- Actually **sending** push notifications. Devices register and the inbox fills;
  nothing dispatches to FCM or APNs yet.
- Multiplayer, teacher/parent portals, premium plans, AI generation, offline sync.

Run `php artisan route:list` before building against anything.
