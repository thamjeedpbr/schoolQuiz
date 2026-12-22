# School Quiz — Backend Documentation

Backend-only Laravel API for a gamified quiz app for Kerala school students (Classes
1–10), focused on the **LSS (Class 4)** and **USS (Class 7)** scholarship exams — renamed
**CM Kids Scholarship** from 2026. Objective-type questions, no negative marking.

Consumers: a Flutter mobile app, built separately. Administration is a **Blade panel in
this repo** at `/admin` — server-rendered, session auth, no SPA.

## Read in this order

| Doc | What it covers |
|---|---|
| [architecture.md](architecture.md) | Layers, folder layout, packages, server-authority rules |
| [conventions.md](conventions.md) | Response envelope, base classes, sanitisers, reusable traits |
| [accounts-and-students.md](accounts-and-students.md) | One login, several children: how the split works |
| [admin-panel.md](admin-panel.md) | The Blade admin panel: screens, workflow, how it is built |
| [ai-connectors.md](ai-connectors.md) | The admin panel as an MCP server, for Claude and ChatGPT |
| [uploads-and-storage.md](uploads-and-storage.md) | Compression of uploads, and keeping them on R2, S3, Supabase or this server |
| [database.md](database.md) | Every table, column, index and relationship |
| [feed-engine.md](feed-engine.md) | How questions are selected, repeated and retired |
| [scoring-and-gamification.md](scoring-and-gamification.md) | Points, levels, badges, rewards |
| [ranking.md](ranking.md) | Rollups, leaderboards, toppers, reports |
| [daily-quiz.md](daily-quiz.md) | The one exception to "no quizzes": a fixed daily set per class |
| [api.md](api.md) | Full endpoint reference |
| [subscriptions.md](subscriptions.md) | **Proposed** — plans, the 7-day trial, student slots, payments |
| [roadmap.md](roadmap.md) | Build milestones and later phases |

## The core idea in one paragraph

There are **no quizzes**. Admins fill a question bank tagged by class, subject, difficulty
and type. A student in class *N* is served questions drawn from **all classes ≤ N**, **one at a
time** — answer it, see the result, ask for the next — drawn from their current
difficulty band, randomised within it and ordered easy → hard.
Each answer gets immediate correct/wrong feedback. Correct questions are **retired** for
that student forever; wrong ones **come back** on a spaced ladder until answered
correctly. Every answer feeds points, levels, badges and rankings across seven scopes
(subject, class, school, sub-district, district, state, overall) and five periods (daily,
weekly, monthly, yearly, all-time).

## Local setup

```bash
composer install
cp .env.example .env && php artisan key:generate
# create the database first: CREATE DATABASE school_quiz CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
php artisan migrate --seed
npm install && npm run build      # admin panel styles
php artisan test
```

The seeder creates an administrator for the Blade panel at `/admin`:

```
admin@schoolquiz.test / admin1234
```

Override with `ADMIN_EMAIL`, `ADMIN_PASSWORD` and `ADMIN_NAME` in `.env`, and
**change the password before this is reachable from anywhere real.**

Served by Herd at `http://schoolquiz.test`; `php artisan serve` works too.

The hand-written endpoint overview is [api.md](api.md). The exhaustive reference is
generated from the routes themselves into `public/docs` (browsable page, OpenAPI 3
spec, Postman collection) and committed - `php artisan scribe:generate` rebuilds it.
