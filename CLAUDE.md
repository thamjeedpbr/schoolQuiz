# CLAUDE.md

Guidance for Claude Code when working in this repository.

## What this is

A Laravel app for a gamified school quiz aimed at Kerala students (Classes 1–10),
primarily preparing for the **LSS (Class 4)** and **USS (Class 7)** scholarship exams
(renamed **CM Kids Scholarship** from 2026).

Two front doors, deliberately separate:

- **`/api/v1`** — the student API. Sanctum tokens, JSON envelope, consumed by a Flutter
  app built elsewhere.
- **`/admin`** — the administration panel. **Server-rendered Blade**, session auth,
  Tailwind via Vite. No admin package, no SPA, and **no admin endpoints on the API.**

They share models, Actions and validation, and nothing else.

Full design: [`docs/`](docs/) — start with [`docs/architecture.md`](docs/architecture.md).

The student-facing frontend is a separate Nuxt repository at `../schoolQuiz-Frontend`.
Anything this app sends to a screen a child sees — banner wording, notification copy,
labels — follows the brand guide there:
[`../schoolQuiz-Frontend/docs/design-system.md`](../schoolQuiz-Frontend/docs/design-system.md).
**Colour and layout never travel in an API payload.** The app draws its own cards in
the house palette; a payload that could set a colour is a payload that can make the
home screen look like somebody else's product.

## An account is not a student

One login (`users`) holds one or more `students`, up to `quiz.subscription.max_students`
(5); families that already had more keep them. **Everything about learning belongs
to the student** — class, school, medium, exam category, answers, points, streaks,
badges, every ranking **and the subscription**. The account holds credentials and pays.

Which student a request acts as comes from the **token**
(`personal_access_tokens.student_id`, read via `Support\CurrentStudent`), never from a
header or request body. That is what makes it impossible for one child's credential to
touch a sibling's data, and why only `StudentController` checks ownership.

Registration always creates exactly one student. `NO_STUDENT_SELECTED` means an
account-level token hit an endpoint that acts for a child.

## The one thing to understand first

**There are no quizzes.** No quiz, level, paper or attempt entity exists. There is a
single question bank and a continuous feed:

- Questions are tagged `exam category + grade + subject + difficulty + type + status`.
- A student is served **only their own exam category's questions** - everywhere a
  question is handed out, revision included (`ExamCategory::narrow()`). A question
  with no category belongs to the default category (LSS), never to every category.
  See [`docs/exam-tracks-plan.md`](docs/exam-tracks-plan.md).
- Within it, a student in grade *N* is served questions from **all grades ≤ N**, plus every
  question with **no class at all** — general knowledge and reasoning suit any child,
  so `questions.grade_id` is nullable and null means "any class", not missing data.
  In a category **without classes** (PSC, CAT) there is no class limit at all:
  `Student::classLimit()` is null, and every query that limits by class reads it.
- A question retired for one child is still served to a sibling who has not seen it.
- The feed hands out **one question at a time**; the student answers, sees the result,
  then asks for the next. Questions come from the student's current difficulty band,
  easy → hard.
- Only questions that are **published and verified** are ever served
  (`Question::scopeServable`). Verifying (`verified_at`/`verified_by`, the tick in the
  admin list) means a person checked the wording and answer key; it is separate from
  publishing (`approved_*`). Imports and AI drafts arrive unverified. A question that is
  unpublished, unverified, never answered and in no daily quiz may be deleted for good
  (`isPermanentlyDeletable`, admin-only); anything else is archived.
- Answered **correctly → retired**, and never served again *while unanswered
  questions remain*. Once the bank is exhausted, retired questions come back at
  random as **revision** (`is_revision`), recorded and scored like any other
  repeat attempt — the attempt count carries on, so each pass is worth less than
  the last and a small bank cannot become a points farm. The question stays
  retired however it is answered.
  `config('quiz.feed.revise_when_exhausted')` turns it off.
- Answered **wrongly → returns later** on a spaced ladder until answered correctly.
- Every answer feeds points, badges and rankings across seven scopes and five periods.
- **Points decide the rankings; XP decides the level, and nothing else.** XP
  (`XpCalculator`, `config('quiz.xp')`) comes from every answer, a little for a wrong one,
  and shrinks on repeats like points. Daily rewards pay coins only, so both come from
  answers alone.
- **A level's threshold (`levels.xp_required`) is typed by an admin and moved by nothing
  else** - never derive it from the question bank, which strands children on the level
  they hold whenever content is added below. The ladder has **no top**: past the last row
  each level costs `AppSettings::levelEndlessStep()`. Read it only through
  `Services\Levels\LevelLadder`. A level is never taken back.
- **New questions** (`questions.first_live_at`, set once by `QuestionObserver`; within
  `quiz.feed.new_question_days` and after the student joined) are counted on the journey
  map, served by `feed/next?new=1`, and pay extra XP - never extra points - right first time.
- **Points, XP, level and streak belong to an exam category.** The counters on `students`
  are the category the child is on now; the others wait in `student_category_progress`.
  Any change of category - chosen, derived from a new class, or an admin re-ticking
  classes - runs `SwitchCategoryProgress` (from `StudentObserver::updating`): it parks
  the old category's counters and loads the new one's, or a fresh start. Never move a
  student's category with a bare `UPDATE`; it would carry LSS points into PSC. Coins stay
  with the child.

If you find yourself adding a `quizzes` table, stop — that is not this product. (The
one exception, the daily quiz, is described below.)

## Question groups are the one exception, and they are not quizzes

`question_groups` is a **curated set pointing at questions already in the bank** — a
comprehension passage, a video, or a plain themed set — for content the feed cannot
express: "what did the passage say?" is unanswerable served cold between two maths
questions.

It is not the entity ruled out above, and the difference is the whole point:

- **No attempt, no paper, no score of its own.** Answering inside a group goes through
  `RecordAnswer` into the same `question_responses` and `student_question_states` rows
  as any other answer. Points, the attempt-decay ladder, streaks and all seven
  leaderboards are untouched. No group result is ever stored.
- **Retirement still wins.** A question answered correctly is gone for that student,
  and re-opening the group does not hand it back — `ServeGroupQuestions` excludes it
  rather than re-reserving it, which would otherwise un-retire it and pay full points
  on a second pass.
- **Special days** (type `quiz`) are played five at a time with a report, a certificate
  (earned only once **every** question is attended, right or wrong) and their own
  leaderboard. All of it is **derived** from the answers by `Services\Groups\GroupSets` and
  `GroupLeaderboard` - still no attempt or score table. The apps ask with `?sets=1`;
  without it the whole list is served, which released apps rely on.
- **`questions.level_id`** pins a question to one level. Null means any level, and
  a set level is an **exact match** — not "this level and above". A student's level is
  derived from XP and climbs on its own, so a pinned question stops being served the
  moment they level past it, including ones they never saw. That was a deliberate
  choice; content pinned to a level is content with a window. Filtered in the same two
  places as `is_general`.
  Two deliberate ways back through that window, both in `ServeQuestions` and both
  stateless (a query parameter, nothing stored): **level replay** (`feed/next?level=N`,
  N ≤ the student's level, feature `journey`) serves only questions pinned to N -
  never-answered, then wrong (due or not), then already-right as decayed revision -
  and the **Fix-it Box** (`feed/next?fix_it=1`, counts at `me/fix-it`, feature
  `review`) serves never-answered questions pinned to passed levels, then every wrong
  question at any reached level. Neither ever un-retires a question.
- **`questions.is_general`** (default **true**) decides whether a question also stands
  on its own in the feed. False means group-only, and those are filtered out in **both**
  `ServeQuestions::pool()` **and** `ServeQuestions::revision()` — the second is easy to
  miss and is the path that would leak them back once the bank is exhausted.
- **One medium per group**, like a question: name, description and passage are plain
  text, not the `{"ml": …, "en": …}` JSON used for interface labels. A passage is
  content, not chrome.
- Live means active **and** inside `starts_at`/`ends_at` **and** the student's medium
  **and** at or below their class — the same gate on the listing and on opening one by id.
- **`is_featured`** promotes a set to the home screen; everything live is on the app's
  Quizzes screen either way. It is a display choice, never a permission.
- The Excel importer's **`group` column is translation pairing** — filing a question
  under a set is **`question_group`** (matched on name, same medium), with `general`
  for the `is_general` flag. Do not conflate the two.

The feed is still the product. A group sits beside it, never in front of it.

## The daily quiz is the other exception

`daily_quizzes` is one fixed set a day per `(date, grade, medium)` — the same questions
for every child in a class, each answered **once**, right answers worth
`quiz.daily_quiz.points_multiplier` × their first-attempt value (no speed bonus). It is
the only place a "done today" record exists. Full design:
[`docs/daily-quiz.md`](docs/daily-quiz.md).

- Answers go through `RecordDailyQuizAnswer` into ordinary `question_responses`, so
  leaderboards, levels, streaks and badges include them, and they spend the lapsed-family
  allowance (`AssertAnswerAllowance`) and the daily scoring cap.
- They **never touch `student_question_states`** — a daily answer neither retires a
  question nor schedules a review.
- What it draws from is an admin's choice per exam category (Content → Daily quiz,
  `Support\DailyQuizRules`): subjects, classes, difficulty, types, size, and whether
  premium, level-pinned, group-only and photo questions count (by default none do).
  Published, verified, own category and own medium are not choices.
- It is **open to every child, paid or not** (`Plan::allows()`), and once done the apps
  and WhatsApp say how long until the next one (`DailyQuiz::nextOpensAt()`).
- Do not grow this into a general quiz system. A second quiz-like feature belongs on
  question groups or the feed.

## Exam categories are data, not code

LSS, USS and NMMS are rows in `exam_categories`, each defined by the classes ticked
against it in `exam_category_grade`. There is **no `if ($class <= 4) return 'LSS'`
anywhere** — an admin adds a category, moves a class between categories, or renames one
without a deploy. A student's category is derived by `ExamCategory::forGrade()` and cached
on `users.exam_category_id` by `StudentObserver`; overlapping categories are resolved by
`order` (lowest wins). While `exam_category_locked` is false the category always tracks
the class — a category the family chose (at sign-up, adding a child or switching) sets the
id and the lock together, never inferred. The lock is what keeps a PSC candidate on PSC
when their school class changes; it is not a leftover to drop.

Each category is its own track ([`docs/exam-tracks-plan.md`](docs/exam-tracks-plan.md)):
a student is served only their own category's questions (classes ≤ theirs within it),
sees only its subjects, level ladder and banners, and is **ranked only on its boards**.
Points stay in the category they were earned in - `daily_student_stats` is keyed by
category, so switching category starts again on the new boards, and the student's own
points, level and streak are swapped with it (`student_category_progress`). The admin panel works on
one category at a time (`Support\AdminCategory`, the sidebar's "Working on"); the MCP
server never reads that session - a connection names its category. Null on a row means the
default category (`ExamCategory::defaultId()`, lowest `order`), never "all". For now every
class is ticked against LSS, so every student is on LSS.

A category **uses classes or not** (`exam_categories.uses_grades`). With classes (LSS,
USS, NMMS) a student has one of the category's ticked classes and is served that class
and below. Without (PSC, CAT) no class is asked for, nothing served is limited by class
(`Student::classLimit()` is null), the daily quiz is one set for the whole category, and
there is no class leaderboard. Registration, `POST /students` and `PATCH /students/{id}`
may name a category; the class must then be one of its own
(`Requests\Concerns\ChoosesExamCategory`).

## Non-negotiable rules

1. **One response envelope.** Every controller extends `Api\V1\BaseController` and returns
   via the `ApiResponse` trait (`ok`, `created`, `noContent`, `paginated`, `fail`).
   Never `return response()->json([...])` or a bare array from a controller.
2. **Answers never leak.** `GET /feed/next` must never include `is_correct`, correct
   options or `explanation`. That is enforced by using `FeedQuestionResource` (which has
   no such fields) — not by remembering to strip them.
3. **Server-authoritative.** Grading, scoring, timing, difficulty progression and
   repeat-suppression are decided server-side. Never trust a client-supplied `is_correct`,
   score or elapsed time as truth.
4. **A correct answer scores on any attempt, but the value decays**
   (`config('quiz.scoring.attempt_decay')`, recorded as
   `question_responses.attempt_number`). The first attempt is worth 1.0; **every
   multiplier after it must stay strictly below the one before, and below 1.0** — that
   is what makes deliberately answering wrong a losing move, and it is the only thing
   keeping the leaderboards honest now that retries score. `min_points` guarantees a
   correct answer is never worth nothing.
5. **Business logic lives in Actions/Services**, not controllers. Controllers validate,
   invoke, and serialise.
6. **Two different bilingual strategies — do not mix them up.**
   - *Interface labels* (class, subject, topic, exam category names) are a JSON column
     `{"ml": "...", "en": "..."}` via the `Translatable` cast, resolved to a string only
     in API Resources. The language comes from **Accept-Language, then English** —
     `Support\Locale` deliberately ignores `medium_preference`, because switching child
     should not re-label the whole app around a parent.
   - *Questions are not translatable rows.* A question is written in **one** medium
     (`questions.medium`) as plain text. `medium_preference` decides which question
     rows a child is served — that, and nothing else, is its job. The Malayalam and English versions of a question
     are **separate rows** linked by `translation_group_id`. A student is served only
     their own medium, and answering one retires the whole group.
   - *One exception:* `questions.medium` is **nullable**, and null means **any medium** —
     content with no language in it, like `7 × 8 = ?` with numeric options. Those are
     served to both children from one row, and must never be given a translation twin
     (they already are both languages); `linkTranslation` refuses it. In the Excel
     importer `any` has to be typed — a **blank** medium column still means `ml`,
     because reading blank as "any" would put Malayalam text in front of English
     students the first time somebody forgot the column.
7. **Sentinel `0`, never `NULL`**, in ranking tables for "all subjects" / "all grades" /
   "not applicable" — MySQL unique indexes do not dedupe NULLs.
8. **"Today" is India time.** The app (`Asia/Kolkata`) and its MySQL connection
   (`+05:30`) must stay on the same clock, so the day turns over at midnight IST
   in PHP and in SQL alike. Read the day through `PeriodKey`; never put a time zone
   in `.env` or convert to UTC for a day boundary. See [`docs/timezone.md`](docs/timezone.md).
9. **Nothing is hard-coded.** Points, caps, review ladder, difficulty thresholds, feed
   size and grace windows all live in `config/quiz.php`.

## Subscriptions belong to the student, per exam category

One subscription per **student per exam category** (`subscriptions.student_id` +
`exam_category_id`); `user_id` is only the account that pays. Two children on one
account can be on different plans at different prices - an LSS plan and a USS plan.
The row that counts is the one for the category the student is in **now**
(`Student::currentSubscription()`), so moving class into a new category moves them to
another row.

Plans are sold per category: `plans.exam_category_id`, null = every category. A
category's own plans **replace** the general ones on its price list
(`Plan::scopeOfferedTo`); checkout and the admin grant refuse a plan for another
category (`PLAN_NOT_FOR_CATEGORY`). Every student gets a **7-day trial once in each
category they are in** (`StartTrial::forStudent` - at registration, `POST /students`,
and from `StudentObserver`/`ResyncExamCategories` when the category changes); the trial
is an ordinary row, so one code path answers "what may this child do". **A trial or paid
plan opens everything**, premium included (`Plan::allows()`); there are no tiers, and only
the FREE plan has features to tick. Each plan covers
one student; `max_students` (5) is a plain cap on children per account. Extra child
slots are retired (`AppSettings::extraStudentsEnabled()` is always false).

A lapsed student (expired, or no row for their category) **plays the daily quiz and
nothing else**: `config('quiz.subscription.lapsed_daily_limit')` is **0**, so every
other way to get a question - feed, journey replay, Fix-it Box, groups, WhatsApp's feed
questions - answers `SUBSCRIPTION_REQUIRED` (402), which the apps turn into a "see
plans" popup. The allowance is counted per student. WhatsApp serves such a child today's
daily quiz instead (`QuizQuestions::dailyOnly`), then a signed-in Subscribe link. They
keep every point they earned. Nothing is ever deleted.

Enforcement points - `POST /students` (under the cap?), `AssertAnswerAllowance` (within
today's allowance? - in `RecordAnswer`, and before serving in `feed/next` and a group's
`show`), `ServeQuestions` (may premium questions be served?) and the feature gates. Read
them through `Support\CurrentSubscription`, which takes a **Student** (null = free
tier). Account-level endpoints that act for a child (`GET /subscription`, checkout) use
`CurrentStudent::forAccountRequest`: the token's child, else an owned `student_id`, else
the default child. A student with **no** subscription row is lapsed, never unlimited.

WhatsApp plays as one child per chat (`whatsapp_chats.student_id`, "🔄 Switch child" in
the menu once an account has two); allowances, plan lines and Subscribe links are that
child's, and Subscribe opens `/app/subscription?student={id}`.

Administrators create plans (with an exam category) and prices under **Selling**, and
grant or extend one child's access by hand from the subscriptions screen — every change
writes a `subscription_events` row naming who did it and why.

Families pay online through **Razorpay**: `checkout` reserves an order, the browser's
`confirm` and the signed webhook both run the idempotent `ApplyPayment`, and **the
webhook is the source of truth**. The gateway is chosen by `GatewayResolver`, and
**`FakeGateway` must never run on a real server** — its signing secret is in this repo,
so it would accept forged payments. Without Razorpay keys outside `local`/`testing`,
`UnavailableGateway` switches payments off (`PAYMENTS_UNAVAILABLE`). Automatic renewal,
cancel, refunds and an admin payments ledger are not built.

Design and the decisions behind it: [`docs/subscriptions.md`](docs/subscriptions.md).

## Layout

```
app/
  Actions/       one invokable class per operation (ServeQuestions, RecordAnswer, …)
  Services/      Feed/, Grading/, Ranking/, Scoring/, Reports/
  Enums/         backed enums — the single source of truth for every type/status column
  Http/Controllers/Api/V1/         student + public endpoints
  Http/Controllers/Admin/          Blade admin panel (session auth)
  resources/views/admin/           panel screens
  resources/views/components/admin/  shared table, field, form-shell components
  Http/Requests/ all extend BaseFormRequest (sanitisation happens there)
  Http/Resources/ all extend BaseApiResource
  Models/Concerns/  HasTranslations, HasContentStatus, HasActiveFlag, HasOrdering
  Support/       ApiResponse, Sanitizer, Translatable, Locale, PeriodKey
config/quiz.php  every tunable knob
docs/            design documentation (read before changing schema or feed logic)
```

## Commands

```bash
php artisan test                    # Pest — the primary gate
php artisan migrate:fresh --seed    # rebuilds, and creates admin@schoolquiz.test / admin1234
npm run build                       # admin panel styles - commit public/build with any panel change, the live deploy does not build
php artisan migrate:fresh --seed    # rebuild local DB with demo data
vendor/bin/phpstan analyse --memory-limit=1G   # Larastan level 6, must stay clean
php artisan quiz:rebuild-leaderboards --period=daily
php artisan quiz:refresh-leaderboards --force   # what the scheduler runs; intervals are panel settings
php artisan quiz:repair-daily-stats      # reconcile the rollup against the answers
php artisan quiz:archive-toppers --period=monthly
php artisan quiz:release-stale-serves
php artisan quiz:shift-timestamps --dry-run   # one-off UTC -> IST repair, see docs/timezone.md
php artisan quiz:clear-questions --dry-run   # empty the bank + answer history; --scores resets what it earned
php artisan uploads:optimize --dry-run    # compress old uploads and move them to the chosen storage
php artisan backup:run                    # DB + uploads to every BACKUP_DESTINATION_DISKS
php artisan db:seed --class=SchoolSeeder  # all 12,760 Kerala schools (in migrate:fresh --seed)
php artisan schools:import file.xlsx      # corrections to the school master list
php artisan questions:import file.xlsx    # a batch of past papers
php artisan db:seed --class=DemoSeeder    # families, history, boards, mixed subscription states
php artisan scribe:generate               # regenerate public/docs
php artisan push:send-due                 # scheduled announcements (the scheduler runs it every minute)
php artisan push:daily-quiz-reminders     # the daily quiz reminder, at the time set in the panel (same)
php artisan queue:work                    # required for AI question generation (database driver)
```

AI question generation (panel: Content → Questions → **Generate with AI**) is documented
in [`docs/ai-generation.md`](docs/ai-generation.md): models + API keys are `ai_models`
rows (keys encrypted, admin-only), generation is a queued job writing drafts a human
confirms, and every draft passes the same validation as the Excel import.

Served locally by Herd at `http://schoolquiz.test`. Database: MySQL `school_quiz`,
`utf8mb4_unicode_ci` (required for Malayalam). Redis is **not** installed — queue and
cache use the `database` driver.

## Testing expectations

New feed, scoring or ranking behaviour is not done until there is a Pest feature test for
it. The tests that must never be deleted or weakened:

- a correctly answered question never appears in the feed again
- a wrong question reappears after its interval and retires once answered correctly
- the feed hands out one question at a time
- a retry scores less than a first-time correct answer, and never zero
- a grade-*N* student receives only grade ≤ *N* questions - and, in a category without
  classes, every class's questions of that category
- a student is never served, and may never answer, another exam category's question -
  in the feed, in revision, in a group or in the daily quiz
- a student receives only questions in their own medium, and answering one retires its
  translation twin
- the feed payload contains no `is_correct` / `explanation` keys
- wrong-then-right earns less than right-first-time
- the envelope-consistency sweep across every registered `api/v1` route
- two children on one account keep separate answers, points, streaks and mediums
- a token for one child cannot read or write another child's data
- the incremental daily rollup equals a full recomputation from `question_responses`
- a student is ranked only on their own exam category's boards, and points earned in one
  category never count on another's, even after a switch the same day
- each category has its own subjects, level ladder and banners, and a student sees only
  their own category's
- a class chosen with a category must be one of that category's classes
- the admin panel lists and saves only the category it is working on
- switching category parks the old category's points, XP, level and streak and brings them
  back on return, however the category changed
- adding questions never moves a level's threshold, and no student ever loses a level
- a scoped board excludes students who are not part of that scope (no school = not
  "rank 1 of school 0")

## Phone verification

Registration, phone login and password reset can prove a phone number two ways, chosen
under System → Settings (`AppSettings::phoneVerificationMethod()`: `off` | `otp` |
`whatsapp`, default off): a typed WhatsApp OTP, or the student messaging **our** number
with a one-time code that Quikpair's signed webhook (`POST /webhooks/quikpair`) reports.
A proof is single-purpose, single-use and bound to its number. **Sign-up is saved first**
(`pending_registrations`, encrypted, pruned after a day) and `CompleteRegistration` makes the
account when the proof arrives, from the webhook or the waiting page. Every link we send on
WhatsApp works once, for one hour; used or expired it ends on the login page. QuikPair is connected
from the panel (System → WhatsApp → **Connect with QuikPair**), which stores the key,
registers the webhook and creates the OTP template; **while connected it is the WhatsApp
sender**, overriding `WHATSAPP_DRIVER`. With no connection and no `QUIKPAIR_WEBHOOK_SECRET`
the webhook refuses everything. The `whatsapp` method cannot be chosen without a number and
webhook secret (`Support\WhatsappInbound::ready()`), and counts as off if they go away later. Design: [`docs/phone-verification.md`](docs/phone-verification.md).

## WhatsApp assistant

Families who message our number get answered (System → WhatsApp, off by default):
a menu with sign-in links behind buttons, questions from the child's own feed
(`ServeQuestions`/`RecordAnswer`, never a second scoring path; paid children only -
a trial or no plan plays just the Daily Quiz there, which every child has), and for numbers with no account a free demo and sign-up. Questions and
sign-up run as a WhatsApp Flow form or in the chat - the admin's choice, with the
chat used until Meta publishes the form. **Who is asking is the number the
signed webhook says the message came from**, and a form's number comes from our own
`flow_token` - never from anything typed. Demo answers are graded server-side and
recorded nowhere. The form endpoints `POST /whatsapp/flows/{register,quiz}` answer
in Meta's `{screen, data}`, which is why they live outside `api/v1`. Design:
[`docs/whatsapp-assistant.md`](docs/whatsapp-assistant.md).

## AI connectors (admin MCP server)

The admin panel is also a remote **MCP server** at `/mcp` (`routes/mcp.php`), with its own
OAuth 2.1 server (`/oauth/*`, `/.well-known/*`) and the consent screen inside the panel
(`/admin/connect/authorize`), so Claude and ChatGPT can work on the question bank as one
signed-in panel user. Managed under System → **AI connectors**, which also makes personal
tokens for Claude Code. Adapted from QuikPair's MCP server. Rules:

- A tool (`app/Services/Mcp/Tools`) is a thin adapter: the panel's FormRequest
  (`Tool::validateWith`), the panel's policy, the panel's Action. Never a rule of its own.
- Everything an assistant creates is an **unverified draft**; status changes only through
  `set_question_status`, where `publish`/`delete` are checked per question.
- Write tools are hidden from and refused on read-only connections.
- Question groups save through `SaveQuestionGroup`, shared with the panel's group form.
- Classes, subjects, topics, exam categories, banners, levels, badges and rewards save
  through the screen's own `CrudController::save()` (`PanelForm`, `Tools\SavePanelRecord`).
  Who may change them is `AdminPolicy`; nothing is deleted, only switched off.
- Certificates, explanations, leaderboard intervals and the daily quiz reminder save through
  `SettingsController::rules()`/`store()` and `PushNotificationController::storeReminder()`;
  a board is opened by `LeaderboardReport::open()`, for the panel and MCP alike. What an answer
  earns (points, XP) stays in `config/quiz.php`, editable by neither.
- Push notifications send, schedule and cancel through the panel's Actions (`NotificationTool`).
  `send_notification` goes out at once, in one step when the person has said to send. The
  Firebase key is never readable or changeable here.
- Pictures arrive by https link, ChatGPT attachment (`openai/fileParams`) or a signed
  upload link (`get_upload_link`). Anything fetched goes through `RemoteImage` (https,
  public addresses only, 4 MB) - never fetch a chat-supplied URL any other way.
- JSON-RPC, not the API envelope - `/mcp` is not under `api/v1`.

Design: [`docs/ai-connectors.md`](docs/ai-connectors.md).

## Uploads and storage

Every kept upload goes through `addMedia()`, where `Services\Uploads\UploadFileAdder`
compresses it and files it on the storage chosen under System → Settings (this server, or
an R2/S3/Supabase bucket from `storage_connections`). Never store an upload another way.
Pictures and help desk screenshots have separate defaults: **a bucket with a public address
must never hold screenshots**, because media paths are guessable. Changing the default
moves nothing. Design: [`docs/uploads-and-storage.md`](docs/uploads-and-storage.md).

## Push notifications

A notification says where a tap goes with a **key** (`Enums\PushDestination`) and an
optional id, never a URL; each app maps it to a screen and opens the inbox for a key it
does not know, so a released key is never renamed. `student_ids` name the children it is
about, because a device belongs to the account. Announcements can be scheduled, repeated
(daily / weekly / monthly) and aimed at paid or not-paid families; the daily quiz reminder
is off until an administrator turns it on, one push per family per day.

A push cannot be called back: every way of sending goes through `ComposePushBroadcast` or
`SendScheduledPushNow`, which hold the locks, the limit a minute and the guard against the
same one twice - never dispatch `DeliverPushBroadcast` from anywhere else. "Send now" on a
repeating one sends a copy and leaves its schedule. Saved messages are `push_templates`; the
starters are in their migration, so no deploy overwrites an administrator's edits. Design:
[`docs/push-notifications.md`](docs/push-notifications.md).

## Help desk and the answer explanation switches

- **Help desk** (`support_tickets` / `support_messages`) is a student ↔ admin chat with
  screenshots, tied to a question when there is one. Screenshots are on private storage
  and only ever handed out as signed, expiring URLs. Full design:
  [`docs/help-desk.md`](docs/help-desk.md).
- **Explanations** (the "instruction" shown under a question after answering) need two
  switches on: the site-wide one under System → Settings (`AppSettings`, off until an
  admin turns it on) and the question's own `show_explanation` (on by default). The
  answer endpoints read `Question::explanationForStudent()`, never `explanation`.

## Screenshots in the app

Which app screens block screenshots and screen recording is an admin choice (System →
Settings → **Screenshots in the app**): `AppSettings::screenshotBlockedScreens()`, keys
from `Enums\AppScreen`, only `questions` by default. The app reads them from the public
`GET /app-config` and maps its own pages to the keys, so a released key is never renamed.
The website cannot block screenshots.

## Not built yet

Do not assume these exist because `docs/` mentions them:

- **SMS.** There is no SMS gateway. Phone-only accounts are reached on **WhatsApp**
  instead - see [`docs/whatsapp.md`](docs/whatsapp.md). Indian numbers only.
- **Pushes to iOS.** FCM pushes go to Android and web devices only
  (`quiz.push.platforms`); iOS devices register and are skipped. See
  [`docs/push-notifications.md`](docs/push-notifications.md).
- Multiplayer, teacher/parent portals, premium plans, AI generation, offline sync.

Run `php artisan route:list` or `php artisan list` before building against anything.
