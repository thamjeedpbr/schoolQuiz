# Roadmap

## Build milestones (this repo)

| # | Milestone | Contents |
|---|---|---|
| **M0** | Skeleton + shared foundation | Laravel install, packages, MySQL, Pest, Larastan. Then `ApiResponse`, `BaseController`, `BaseApiResource`, `BaseFormRequest` + `Sanitizer`, `BaseModel` + concerns, `Translatable`/`Locale`/`PeriodKey`, `DomainException` hierarchy, exception envelope mapping, route groups, `config/quiz.php` |
| **M1** | Geography, schools, taxonomy, users, auth | states → districts → sub-districts → schools + searchable dropdown; grades, subjects, `grade_subject`, topics, exam categories; Sanctum auth with optional school; observer geo denormalisation; roles seeder |
| **M2** | Question bank + admin CRUD | `questions`, `question_options`, MediaLibrary, per-type payload validation, draft → active workflow, admin CRUD, bulk status, Excel import, bilingual LSS/USS seeder |
| **M3** | Feed + answering engine | `student_question_states`, `question_responses`, subject/topic progress; `ServeQuestions`, `RecordAnswer`, five graders, `UpdateProgress` (which also advances the difficulty band), `ScheduleReview`, `ReleaseStaleServes` |
| **M4** | Scoring, XP, gamification | `PointsCalculator`, first-attempt-only scoring, daily cap, answer-path updates, levels/badges/rewards |
| **M5** | Ranking & reporting | `daily_student_stats` upsert + repair, `LeaderboardBuilder` across all scope × period combinations, `ArchiveToppers`, leaderboard/topper/rank endpoints, admin reports |
| **Accounts & students** | One login, many children | `students` table; every learning table re-keyed to `student_id`; token-bound student; `/students` endpoints |
| **M6** | Hardening | school and question imports, question images, rate limits, model policies, envelope-consistency sweep |
| **M7** | Docs & the last endpoints | password reset, device registration + inbox, query-builder wiring, generated API docs, demo seed, README |

Estimated ~10–12 working days for M0–M7.

## Product phases beyond the MVP

The schema is already shaped for these, so none of them requires a destructive migration.

| Phase | Adds | New tables |
|---|---|---|
| **2 — Engagement** *(largely in M4/M5)* | daily & weekly rewards, badges, all rankings, push notifications | — |
| **3 — Multiplayer** | 1 v 1 live quiz, random opponent, invite a friend, live leaderboard | `matches`, `match_participants`, `match_questions`, `match_answers` — reuses the same bank and graders. **Requires Redis + Reverb** |
| **4 — Advanced learning** | weak/strong topic analysis, smarter re-asking, student & monthly reports | none — `student_topic_progress` and `question_responses` already carry the data |
| **5 — Teacher & parent** | teacher dashboard and own question sets. *A parent already sees every child's progress via `GET /students`.* | `teacher_student` |
| **6 — Premium** | subscriptions, a 7-day trial, 2 included students with paid extras, payments (UPI / card / net banking) | `plans`, `plan_prices`, `subscriptions`, `payments` — `is_premium` already exists on `questions`. **Designed in [subscriptions.md](subscriptions.md); not built.** |
| **7 — AI** | personalised sets, AI question generation, learning-path suggestions | `ai_generation_jobs`, `ai_suggestions` |
| **8 — Expansion** | more languages, offline mode, school accounts, district/state competitions, cloud backup | `content_versions` + sync cursors, `audit_logs`. Extra languages need no migration — translatable columns are JSON |

## Known deferrals

- **Redis is not installed.** Queue and cache run on the `database` driver. Phase 3 needs
  Redis before live multiplayer can start.
- **Payment gateway** (Razorpay assumed) is not chosen until Phase 6.
- **OTP phone login** slots into the existing auth controllers without a schema change —
  `users.phone` already exists.
- **The school master list** is seeded in full (12,760 schools, from KITE's Sametham
  directory); `schools:import` loads corrections and additions from a spreadsheet.
