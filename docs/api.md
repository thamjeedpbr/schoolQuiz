# API reference

Base path `/api/v1`. All responses use the envelope described in
[conventions.md](conventions.md).

> **This page is the overview.** The exhaustive reference — including every request
> field — is generated from the routes into `public/docs`; see *Generated reference*
> near the foot of this page.

Auth is **Sanctum bearer tokens**: `Authorization: Bearer <token>`.

**An account is not a student.** One login holds one or more children, and the token
carries which child it acts as — see
[accounts-and-students.md](accounts-and-students.md). Login returns a token already
bound to the default student, so a single-child account needs no extra step.

Language: the current student's `medium_preference` wins; `Accept-Language` applies
where no student is known (the public catalog), falling back to `ml`.

## Public

| Method | Path | Notes |
|---|---|---|
| POST | `/auth/register` | creates the account **and its first student**: name, password, `grade_id` (unless the chosen category has no classes), optional `exam_category_id` (see *Exam category and class* below), optional email/phone, `student_name` (required: the first student), optional `school_id` **or** `school_name_other`, optional `medium_preference` |
| POST | `/auth/register/check` | is this number free? `registered`, `new`, or this device's own `pending` sign-up to fill the form in with |
| POST | `/auth/register/start`, `/auth/register/finish` | sign-up while phone verification is on: save the form, prove the number, get a token - see [`phone-verification.md`](phone-verification.md) |
| POST | `/auth/login` | email or phone + password → token |
| POST | `/auth/forgot-password` | `{login}` — email or phone. **Always the same reply**, so it cannot be used to discover which accounts exist |
| POST | `/auth/reset-password` | `{email, code, password, password_confirmation}` → a fresh token; every other device is signed out |
| POST | `/auth/logout` | revokes the current token |
| GET | `/auth/me` | the account with all its students |
| GET | `/ping` | health check; returns the app name, version and resolved locale |
| GET | `/plans` | the price list — public, because the pricing page must be crawlable |
| GET | `/app-config` | how the installed app should behave: `screenshots.blocked` lists the screens (`Enums\AppScreen` keys) that cannot be captured. An empty list blocks nothing; a key the app does not know is ignored |
| GET | `/banners` | home-screen promotional cards, live ones in display order. An empty list is the normal answer |
| GET | `/catalog/grades` | |
| GET | `/catalog/exam-categories` | LSS / USS / NMMS / PSC with the classes that define each (`grades`), `uses_grades` (false: ask for no class) and `is_published` (open for sign-up) |
| GET | `/catalog/mediums` | Malayalam / English, each labelled in its own language |
| GET | `/catalog/states` | |
| GET | `/catalog/districts?state_id=` | |
| GET | `/catalog/sub-districts?district_id=` | |
| GET | `/catalog/schools?search=&district_id=&sub_district_id=` | paginated dropdown; `search` matches English name, Malayalam name and school code |

Password reset sends a short **numeric code** by email, not a link — the client is a
phone app and the code is typed in. It expires after 15 minutes and burns itself after
5 wrong guesses. Accounts registered with a **phone number only** cannot self-serve:
there is no SMS gateway yet, and `forgot-password` answers them identically anyway
rather than confirming the number is registered.

School is **optional** at registration — a student may send neither `school_id` nor
`school_name_other`.

`/banners` is public on purpose: nothing in it depends on who is asking, so the app can
draw the home screen's furniture before the child's own data lands. Note what the
payload does **not** contain — no colour, no size, no layout. The card is drawn by the
client in the house palette; a banner that could carry its own styling is a banner that
can make the home screen look like a different product. `link_url` is either an in-app
path (`/app/play`) or a full external URL, and the client decides how to open each.

`GET /tutorial` (public) returns the how-to-use topics in both languages at once:
`{key, emoji, title: {ml, en}, steps: {ml: [], en: []}}`. The text is in `config/tutorial.php`.

## Student — `auth:sanctum` + role `student`

| Method | Path | Notes |
|---|---|---|
| GET | `/catalog/subjects` | **authenticated** — only subjects with at least one question the student could be served (their medium or none, classes 1…theirs or none, live, general, pinned to no level or the student's current one, premium only on a plan with it). Not tied to `grade_subject`: a new subject appears once its first question is published |
| GET | `/feed/next?subject_id=&type=&mode=` | `mode` is `random` (default) or `timed`. Each filter is a plan feature — `FEATURE_LOCKED` if the plan leaves one out; see docs/subscriptions.md rule 6. **One question.** Answer it, then call again for the next. **Never contains `is_correct` or `explanation`.** `NO_QUESTIONS_AVAILABLE` when the pool is exhausted. With `mode=timed` also `exam_category_id=` and `difficulty=`; only subjects and categories listed for Timed Quiz are accepted. `new=1` serves only recently added questions not yet tried; `level=N` replays a level, new ones first |
| GET | `/feed/timed-options` | what a Timed Quiz can be filtered by for this student: `subjects`, `exam_categories` (at most the student's own - kept as a list for older builds), and `difficulties` (`{value, label}`). `types` is always `[]`: a Timed Quiz mixes every question type at random, and the empty list hides the picker in released apps. Admin-listed, and only options with a question behind them. Locked with `timed_quiz` |
| POST | `/answers` | `{question_id, answer, time_taken_ms}` |
| GET | `/daily-quiz` | today's set for the student's class and medium — `total`, `answered`, `correct`, `points_earned`, `points_multiplier`, `is_complete`, `next_quiz_at`, and `questions` still to answer (feed shape, no answers). Builds the set on first request. `NO_DAILY_QUIZ` when there is nothing to build it from. See [daily-quiz.md](daily-quiz.md) |
| POST | `/daily-quiz/answers` | `{question_id, answer, time_taken_ms}` — each question once; right answers × `points_multiplier`. Returns `{answer, daily_quiz}`: `answer` is the `POST /answers` verdict, `daily_quiz` the progress after it |
| GET | `/me/progress` | points, XP, level (with `xp_into_level` and `xp_to_next` for the bar), streak, totals, and per subject `answered`, `correct`, `accuracy`, `points` and mastery |
| GET | `/me/stats?period=weekly` | answered / correct / accuracy / time |
| GET | `/me/review` | wrong questions due for re-practice |
| GET | `/me/badges` | every active badge (plus retired ones already earned) with `progress` / `target` / `percent`, `after_level` and `locked`; `icon_url` is the uploaded picture (null: draw the emoji in `icon`) |
| GET | `/me/rank?period=&subject_id=` | rank, points and `out_of` for **every** scope of the student's own exam category in one call; `null` for scopes the student is not part of (and for `grade` in a category without classes). An `exam_category_id` from old builds is ignored |
| GET | `/me/top-ranks` | every **current** main board (all subjects, categories, classes) the student is high enough on, with at least `quiz.ranking.title_min_board` students. How far down each scope goes is set under System → Settings → Certificates (`home_certificate_rank_{scope}`, default 10). First places first, then widest scope, longest period, better rank. Feeds the home topper banner and certificate (the app shows only the first, best one). `certificates_enabled`; while that is off (System → Settings → Certificates) `titles` is always empty. Feature `leaderboards` |
| GET | `/me/certificate?scope=&period=` | the leaderboard's certificate: the student's own place on that one live board (same filters as `/leaderboards`), at any rank unless an admin set a limit (System → Settings → *Leaderboard certificates go down to place*, `certificate_rank_limit`, default -1 = no limit). `{certificates_enabled, title}`; `title` has the `/me/top-ranks` shape, null when ranked below that limit, not on the board, the board has fewer than `title_min_board` students, or certificates are switched off. Feature `leaderboards` |
| — | *profile edits moved* | use `PATCH /students/{id}` — class, school, medium and exam category belong to the child |

### Students on the account

| Method | Path | Notes |
|---|---|---|
| GET | `/students` | every child with progress — the family dashboard |
| POST | `/students` | add a child. `exam_category_id` optional, as at registration |
| GET · PATCH · DELETE | `/students/{id}` | one child; delete refuses the last (`LAST_STUDENT`) |
| POST | `/students/{id}/token` | switch child — returns a token bound to them |
| POST | `/students/{id}/default` | which child the app opens on |
| GET | `/subscription` | plan, status, days left, slots used and free |

**Exam category and class.** Registration, `POST /students` and `PATCH /students/{id}`
take an optional `exam_category_id` (active and published). Chosen, it is kept whatever the
class does later. `grade_id` is then required unless the category has `uses_grades: false`,
and must be one of the category's `grades`. Left out, the class decides the category.
`PATCH` with `exam_category_id: null` returns to automatic. Everything a student is served
and ranked on is their own category's: a switch starts again on the new category's boards.

Adding a child past the plan's limit returns **`STUDENT_LIMIT_REACHED`** (409) carrying
`students_used` and `student_slots`, so the app can offer the extra slot rather than
showing a dead end.
| GET | `/leaderboards?scope=&period=&subject_id=&scope_id=` | Always the student's own exam category's board; an `exam_category_id` from old builds is ignored. Scope defaults to the caller's own school/district etc, so the app needs no ids. `SCOPE_NOT_AVAILABLE` when the student is not part of that scope, and for `grade` in a category without classes. Only the top `quiz.ranking.board_size` (10) places, one page (`page` ignored, `per_page` may ask for fewer); `meta.me` is the caller's own row when they are below those places (null when inside them or not on the board), `meta.out_of` the whole board's size |
| GET | `/toppers?scope=&period=&period_key=` | Archived winners of closed periods; defaults to the last closed one |
| GET | `/rewards` | the daily-login cycle, today's position and whether it is still unclaimed; each reward's `icon_url` is its uploaded picture, or null |
| POST | `/rewards/daily/claim` | grants today's coins (never points); idempotent per day, a repeat returns `REWARD_ALREADY_CLAIMED` |

### Devices and the inbox

Both belong to the **account**, not to a child: one tablet shared by three siblings is
one device with one inbox. Which child a notification concerns is in its payload.

| Method | Path | Notes |
|---|---|---|
| POST | `/devices` | `{token, platform}` — idempotent by token; the app calls it on every launch, and a phone that changes hands moves to whoever is signed in now. One sign-in has one push token: registering a new one drops the one it had |
| DELETE | `/devices` | `{token}` — what sign-out calls. Scoped to the caller's own devices, and never 404s on a retry |
| GET | `/notifications?unread=1&student_id=` | paginated, unread first then newest; `title` and `body` already resolved to the reader's language |
| GET | `/notifications/unread-count` | the bell badge |
| POST | `/notifications/{id}/read` | |
| POST | `/notifications/read-all` | |

**The phone apps describe the device in headers, on every request** (sign-in and
`POST /devices` included), so support can see what a family uses. All are optional, and
values are percent-encoded UTF-8 (`Uri.encodeComponent`), cut at 60 characters:

| Header | Example |
|---|---|
| `X-Device-Platform` | `android` or `ios` — the others are read only with it |
| `X-Device-Brand` | `samsung` |
| `X-Device-Model` | `SM-A145F` |
| `X-Device-OS-Version` | `14` |
| `X-App-Version` | `1.0.12` |

A browser sends none of them: it is read from its `User-Agent`.

The inbox gets badges, level-ups, help-desk replies, the daily quiz reminder and
announcements an administrator sends (`type: "announcement"`, no `student_id`). Once Firebase is
connected in the panel, each is also **pushed through FCM to the account's Android
and web devices** (iOS devices register but are not sent to yet). A push arrives in
the language of the `Accept-Language` the device last registered with, and its
`data` carries `notification_id`, `type`, `destination` and, where there is one,
`student_id` / `support_ticket_id` / `destination_id` / `student_ids` (`"3,5"`) —
strings, as FCM requires.

A tap goes to `destination`, on an inbox row and a push alike: a key such as
`daily_quiz`, or `question_group` with its `destination_id`. The app maps it to a screen
and opens the inbox for one it does not know. `student_ids` (an array on the inbox row)
are the children it is about; if whoever is answering is not among them, switch to the
first before opening it. Empty means any child. The keys and the rules:
[`push-notifications.md`](push-notifications.md).

### `POST /answers`

```jsonc
// request
{ "question_id": 812, "answer": { "option_id": 42 }, "time_taken_ms": 6400 }

// response
{ "success": true, "message": "Answer recorded", "data": {
    "is_correct": true,
    "correct": { "option_ids": [42] },
    "explanation": "…",
    "points_awarded": 10, "scored": true,
    "attempt": 1,
    "streak_correct": 6,
    "level_up": false,
    "badges_earned": [ { "code": "TEN_CORRECT", "name": "Ten Correct", … } ],
    "next_review_at": null
}}
```

Answer shapes by question type:

```jsonc
{ "option_id": 42 }                        // mcq, true_false, image_identify
{ "pairs": { "0": 2, "1": 0, "2": 1 } }    // match — left index → right index
{ "blanks": { "1": "കേരളം" } }              // fill_blank — position → text
```

## Administration

There are **no admin endpoints on this API**. Administration is a server-rendered Blade
panel at `/admin` with session login — see [admin-panel.md](admin-panel.md).

## Listing conventions

Every list endpoint is paginated and takes plain query parameters:

```
?page=2&per_page=25&subject_id=3&status=active
```

`per_page` is capped per endpoint. Unknown parameters are ignored.

What each list offers is declared on the **model**, in `$filterable`, and read by
`Support\Http\BuildsListQueries` — so the same list behaves the same way wherever it
is served, and a filter nobody declared is **rejected** (`INVALID_QUERY`) rather than
silently ignored, which would look like a match on every row.

The package's own syntax works too, and brings sorting and includes with it:

```
?filter[district_id]=3&sort=-code&include=district
```

Both forms are equivalent for declared filters; the flat one is what a mobile client
naturally writes.

### Rate limits

| Group | Budget | Keyed on |
|---|---|---|
| `auth` — login, register | 10/min | IP **and** the login being tried, so one attacker cannot lock every account behind a shared connection |
| `feed` — `GET /feed/next`, `GET /daily-quiz` | 90/min | the student |
| `answers` — `POST /answers` | 60/min | the student |
| `api` — everything else signed in | 120/min | the student, falling back to the account |
| `public` — catalog lookups | 60/min | IP |

Budgets key off the **student**, not the account: a parent with three children
answering on one tablet is legitimate traffic, and keying on the account would
throttle the third child for the first two's activity. Exceeding one returns
`TOO_MANY_REQUESTS` in the usual error envelope.

## Error codes

| `error_code` | Status | When |
|---|---|---|
| `VALIDATION_ERROR` | 422 | invalid input; `errors` holds field messages |
| `UNAUTHENTICATED` | 401 | missing/expired token |
| `FORBIDDEN` | 403 | wrong role |
| `NOT_FOUND` | 404 | |
| `TOO_MANY_REQUESTS` | 429 | rate limited |
| `NO_QUESTIONS_AVAILABLE` | 404 | nothing left, and revision is switched off. With revision on (the default) the feed returns a retired question flagged `is_revision` instead |
| `QUESTION_ALREADY_ANSWERED` | 409 | already answered correctly and retired |
| `SERVE_EXPIRED` | 409 | the serve grace window elapsed — re-fetch the feed |
| `DAILY_LIMIT_REACHED` | 429 | daily scored-answer cap hit; answers still record, points do not |
| `REWARD_ALREADY_CLAIMED` | 409 | |
| `NO_DAILY_QUIZ` | 404 | no daily quiz for this student today — no class set, or nothing in the bank for it |
| `NOT_IN_DAILY_QUIZ` | 422 | the question is not in today's set — re-fetch `GET /daily-quiz` (the day may have rolled over) |
| `DAILY_QUIZ_ALREADY_ANSWERED` | 409 | this question of today's quiz was already answered |
| `SCOPE_NOT_AVAILABLE` | 404 | asked for a school/district board without belonging to one |
| `NO_STUDENT_SELECTED` | 409 | an account-level token hit an endpoint that acts for a child — call `POST /students/{id}/token` |
| `LAST_STUDENT` | 422 | cannot remove an account's only student |
| `STUDENT_LIMIT_REACHED` | 409 | the plan's student slots are all used; carries `students_used` and `student_slots` |
| `SUBSCRIPTION_REQUIRED` | 402 | a lapsed account has used its small daily allowance; carries `daily_limit` |
| `FEATURE_LOCKED` | 402 | the account's plan does not include this feature; carries `feature` (a code from `App\Enums\Feature`) — send them to the plans page |
| `SERVER_ERROR` | 500 | |

## Generated reference

Browsable docs, an OpenAPI 3 spec and a Postman collection are generated from the
routes themselves and committed under `public/docs`:

- `http://schoolquiz.test/docs`
- `public/docs/openapi.yaml`
- `public/docs/collection.json`

Regenerate with `php artisan scribe:generate` after changing routes. This page stays
the hand-written overview; the generated reference is the exhaustive one.

## Not built yet

| Missing | Why it matters |
|---|---|
| SMS delivery | password reset reaches accounts with an **email address** only |
| Push to iOS | iOS devices register, but only Android and web are pushed to |

Anything not in the tables above does not exist. Check `php artisan route:list` before
building a client against it.
