# Database design

MySQL 8.0, InnoDB, `utf8mb4_unicode_ci` (required for Malayalam). Every table has
`id BIGINT UNSIGNED AUTO_INCREMENT` plus `created_at` / `updated_at` unless noted.

**`json¹`** marks a translatable column shaped `{"ml": "...", "en": "..."}`.

Framework/package tables used as-is: `personal_access_tokens`, `sessions`, `cache`,
`jobs`, `failed_jobs`, `media` (MediaLibrary), `roles` / `permissions` /
`model_has_roles` (spatie). Two framework tables are **not** stock — see
`password_reset_tokens` and `notifications` below.

---

## A. Geography & school master

### `states`
| Column | Type | Notes |
|---|---|---|
| `code` | varchar(10) | unique — e.g. `KL` |
| `name_en`, `name_ml` | varchar(150) | |
| `is_active` | boolean | default true |

### `districts`
| Column | Type | Notes |
|---|---|---|
| `state_id` | FK → `states` | cascade |
| `code` | varchar(20) | unique with `state_id` |
| `name_en`, `name_ml` | varchar(150) | |
| `is_active` | boolean | |

Index `(state_id, is_active)`

### `sub_districts`
The 163 educational sub-districts below a district — each an AEO (Assistant
Educational Officer) office, the real unit a school is administered under.
Deliberately the AEO boundary rather than an invented block/municipality split:
it's what Sametham itself uses to list a school, both rural and urban, so it
covers every school with no separate rule for towns.

| Column | Type | Notes |
|---|---|---|
| `district_id` | FK → `districts` | cascade |
| `code` | varchar(20) | unique with `district_id`; positional, e.g. `TVM-01` |
| `name_en`, `name_ml` | varchar(150) | `name_ml` is null — the source is English only |
| `is_active` | boolean | |

Index `(district_id, is_active)`

Seeded by `GeographySeeder` from `database/data/kerala-sub-districts.csv`;
provenance in `database/data/README.md`.

### `schools`
| Column | Type | Notes |
|---|---|---|
| `code` | varchar(20) | **unique** — official school code |
| `name_en` | varchar(255) | |
| `name_ml` | varchar(255) | nullable |
| `sub_district_id` | FK | nullable |
| `district_id` | FK | **denormalised** — ranking groups by it |
| `state_id` | FK | **denormalised** |
| `address_line` | varchar(255) | nullable |
| `place`, `post_office` | varchar(150) | nullable — `place` is the local body's name |
| `pincode` | varchar(10) | nullable |
| `local_body_type` | enum | `panchayat, municipality, corporation`; nullable |
| `assembly_constituency`, `parliament_constituency` | varchar(100) | nullable |
| `latitude`, `longitude` | decimal(10,7) | nullable — Kerala spans roughly 8.2–12.8 N, 74.8–77.4 E |
| `category` | enum | `LP, UP, HS, HSS` |
| `management` | enum | `govt, aided, unaided, cbse, others` |
| `medium` | varchar(50) | nullable |
| `class_from`, `class_to` | tinyint unsigned | nullable — the classes the school actually teaches; `category` only approximates this (two HSS can run 1–12 or 8–12) |
| `phone`, `email` | varchar(100) | nullable |
| `is_active` | boolean | default true |

Indexes: unique `code` · `(district_id)` · `(sub_district_id)` ·
FULLTEXT `(name_en, name_ml)` for the dropdown search · `(is_active, district_id)`

`School::classRange()` renders `class_from`/`class_to` as "Classes 1-4";
`School::teaches(int $class)` says whether a given class falls in that range.

All 12,760 schools in Kerala are seeded from `database/data/kerala-schools.csv` by
`SchoolSeeder`, so a fresh clone can find a real school without an import. It is
kept out of `GeographySeeder` because most of the feature suite seeds that one and
does not want twelve thousand rows it never reads.

Updates arrive as a spreadsheet:
`php artisan schools:import file.xlsx`. Header names are matched loosely, districts
resolve by name or code, and a bad row is reported by line number and skipped rather
than aborting the file. Re-importing a corrected sheet updates rather than duplicates.
Individual schools can also be added through the admin panel.

---

## B. Accounts and students

**An account is not a student.** One login holds one or more children; everything
about learning belongs to the student. See
[accounts-and-students.md](accounts-and-students.md).

### `users` — the account
| Column | Type | Notes |
|---|---|---|
| `name` | varchar(150) | the account holder |
| `email` | varchar(191) | nullable, unique |
| `phone` | varchar(20) | nullable, unique |
| `password` | varchar(255) | |
| `status` | enum | `active, suspended, deleted` |
| `last_active_at` | timestamp | nullable |
| `email_verified_at`, `remember_token` | | Laravel's own, unused so far |

Roles via spatie: `student`, `teacher`, `parent`, `content_editor`, `admin`,
`super_admin`. Administrators are accounts with no students.

### `students` — a child on an account
| Column | Type | Notes |
|---|---|---|
| `user_id` | FK → `users` | the account, cascade |
| `name` | varchar(150) | |
| `grade_id` | FK → `grades` | this child's class |
| `school_id` | FK → `schools` | **nullable — school is not mandatory** |
| `school_name_other` | varchar(255) | nullable — typed name when not in the list |
| `sub_district_id`, `district_id`, `state_id` | FK nullable | **denormalised from the school** |
| `grade_id` (above) | | nullable in practice for a category **without classes**: a PSC candidate may sign up with none |
| `exam_category_id` | FK nullable, default LSS | **derived from the class**, unless chosen |
| `exam_category_locked` | boolean | true when the family chose the category (sign-up, adding a child or switching) |
| `medium_preference` | enum | `ml, en` — per child, not per account |
| `dob`, `gender`, `avatar` | | nullable; `gender` is `male` or `female` |
| `status` | enum | `active, suspended, deleted` |
| `is_default` | boolean | exactly one per account — the one the app opens on |
| `points_total`, `level`, `stars`, `coins` | unsigned int | cached counters; points and level are **the current exam category's** (`student_category_progress` holds the others), coins the child's |
| `streak_current`, `streak_best`, `last_activity_date` | | per child, in the current exam category |
| `total_answered`, `total_correct`, `total_wrong`, `accuracy`, `total_time_ms` | | cached |
| `last_daily_reward_at`, `last_active_at` | timestamp | nullable |

Indexes `(user_id, status)` · `(grade_id, status)` · `(school_id)` · `(district_id)` ·
`(state_id)` · `(exam_category_id)`

`StudentObserver` keeps the geo columns in sync with the chosen school and the exam
category in sync with the class. Every counter here is a cache rebuildable from
`question_responses`.

### `personal_access_tokens.student_id`
Which child a token acts as. Carrying it on the credential rather than in a request
parameter is what makes it impossible for one child's token to reach another's data.
A token with no `student_id` is account-level: it can list and switch students, and
nothing else.

`device` **json** · `ip_address` · `user_agent` say what the token is signed in on, for
the admin student page. The `RememberDevice` middleware updates them when a request says
something new. `sign_ins.device` holds the same JSON as it was at sign-in. The client's
own word, so never a basis for deciding anything. Expired tokens (90 days,
`sanctum.expiration`) are deleted nightly by `sanctum:prune-expired`.

### `device_tokens`
`user_id` FK · `token` varchar(255) unique · `platform` enum(`android`,`ios`,`web`) ·
`last_used_at` · `locale` · `device` **json** · `ip_address` · `last_push_at` ·
`personal_access_token_id` FK nullable, null on delete. Belongs to the **account** — a
device is shared by the whole family. The token FK is the sign-in that registered it;
one sign-in keeps one row, so a replaced push token does not linger.

### `password_reset_tokens` — Laravel's table, plus one column
`email` primary · `token` (the **hashed** reset code) · `attempts` tinyint ·
`created_at`.

The reset credential is a six-digit code, because the client is a phone app and a
child types the code out of an email. A short code is guessable in a way a long token
is not, so `attempts` counts wrong guesses and the code burns itself after five.
Rate limiting caps guesses per minute; only this caps guesses per code.

### `notifications` — Laravel's table, with `data` as real JSON
`id` uuid primary · `type` · `notifiable_type` / `notifiable_id` morph · `data` **json**
· `read_at` nullable · timestamps. Index `(notifiable_type, notifiable_id, read_at)`.

Addressed to the **account**, which is what owns the devices a push lands on. Which
child a notification concerns lives in the payload as `student_id`, and the inbox
filters on `data->student_id` — which is why `data` is `json` rather than Laravel's
default `text`. Titles and bodies are stored bilingually and resolved on read: one row
may be read by a child in Malayalam and their parent in English.

### `push_broadcasts` — announcements from the panel
What was said (`title`, `body` json), where a tap goes (`destination`, `destination_id`),
to whom (`grade_id`, `medium`, `plan_audience`, or one `user_id`), and how it went.
`status`: `scheduled` → `queued` → sending → `sent`, or `cancelled` / `skipped` (`note` says
why). A repeating one (`repeat`, `repeat_from`, `repeat_until`) writes its next row as it
goes out. Index `(status, scheduled_at)`.

### `daily_quiz_reminders`
`date` · `user_id` · `student_ids` json · `created_at`. Unique `(date, user_id)`: one
reminder per family per day.

## C. Content taxonomy

### `grades`
`number` tinyint unique (1–10) · `name` **json¹** · `is_active`

### `subjects` — per exam category, not per grade
`exam_category_id` FK nullable (null = the default category) · `code` varchar(30),
**unique `(exam_category_id, code)`** · `name` **json¹** · `icon` nullable · `order` smallint ·
`is_active` · `in_timed_quiz` boolean, default true - listed in the Timed Quiz filters
*(Malayalam, English, Maths, EVS, Basic Science, Social Science, GK …)*

### `grade_subject` — pivot
`grade_id` FK · `subject_id` FK · `order`. Unique `(grade_id, subject_id)`.
Drives the student's subject list across grades 1…N.

### `topics`
`exam_category_id` FK nullable (always its subject's) · `subject_id` FK · `grade_id` FK nullable · `parent_id` self-FK nullable (chapter →
sub-topic) · `name` **json¹** · `order` · `is_active`. Index `(subject_id, grade_id)`.

### `exam_categories` — LSS, USS, NMMS, and anything added later
| Column | Type | Notes |
|---|---|---|
| `code` | varchar(30) | unique — `LSS`, `USS`, `NMMS` |
| `name` | **json¹** | |
| `short_name` | varchar(30) | nullable |
| `description` | **json¹** | nullable |
| `icon` | varchar(255) | nullable |
| `order` | unsigned smallint | **priority** — lowest wins when a class belongs to several categories |
| `is_active` | boolean | usable at all: tagging, derivation, rankings |
| `is_published` | boolean | offered on the registration form; unpublished renders as a "Coming soon" card |
| `uses_grades` | boolean | default true. False (PSC, CAT): no class is asked for, nothing served is limited by class, no class board, and no class is ticked |
| `in_timed_quiz` | boolean | default true — listed in the Timed Quiz filters |
| `daily_quiz_rules` | json | nullable — what its daily quiz draws from ([daily-quiz.md](daily-quiz.md)) |

`is_published` is deliberately separate from `is_active`. An unpublished category is
still a real category — questions can be tagged against it, and a student whose class
falls in it still derives it — it simply is not offered as a choice at sign-up. That is
how USS and NMMS content is built up while only LSS is open to new families.

### `exam_category_grade` — what defines a category
`exam_category_id` FK · `grade_id` FK. Unique `(exam_category_id, grade_id)`,
index `(grade_id)`.

**This pivot is the entire rule.** "Class 4 and below prepare for LSS" is three rows
here, not a condition in code. An admin can add a fourth category, move a class from one
category to another, or rename them — all without a deploy. A student's category is
derived from their class by `ExamCategory::forGrade()`, cached onto
`users.exam_category_id`, and re-derived by `StudentObserver` whenever their class changes.

A student who deliberately prepares for a different exam sets `exam_category_id` **and**
`exam_category_locked` together; while `exam_category_locked` is false the category always
tracks the class. The lock is never inferred from a write. A category chosen at sign-up,
when adding a child or when switching is locked; the class sent with it must be one ticked
here (`Requests\Concerns\ChoosesExamCategory`), unless the category has no classes.

---

## D. Question bank

### `questions`

**A question is written in ONE medium** — or, when it has no language in it at all, in
none. A null `medium` means "any medium": `7 × 8 = ?` with numeric options reads the
same to both children, so one row serves everybody instead of two that have to be kept
in step. Those must never be given a translation twin — they already are both languages,
and `QuestionController::linkTranslation` refuses it. In the Excel importer `any` has to
be typed; a **blank** medium column still means `ml`.

The Malayalam version and the English version
of the same question are separate rows, entered independently — which is how real
LSS/USS papers arrive. `translation_group_id` optionally marks two rows as the same
question, so a student is never served both.

That differs deliberately from `grades` / `subjects` / `topics`, whose names stay
bilingual JSON: those are interface labels, not content.

| Column | Type | Notes |
|---|---|---|
| `medium` | enum, **nullable** | `ml, en` — **a student is only served questions in their own medium**; **null = any medium**, served to both |
| `translation_group_id` | uuid | nullable — shared by the ml and en versions of one question |
| `grade_id` | FK **nullable** | the class this question is pitched at. **Null means *any class*** — always eligible, whatever the student's own class. General knowledge and reasoning are not pitched at a year group. |
| `subject_id` | FK | |
| `topic_id` | FK | nullable |
| `exam_category_id` | FK | nullable, default LSS — **the track it is served in**; null = the default category, never every category |
| `type` | enum | `mcq, true_false, image_identify, match, fill_blank` |
| `difficulty` | enum | `easy, medium, hard` (enum exposes int level 1–3 for ordering) |
| `body` | text | the question, in this row's medium |
| `payload` | json | nullable — per-type answer data, below |
| `explanation` | text | nullable — **only ever returned after answering** |
| `points` | unsigned smallint | nullable — overrides the difficulty default |
| `status` | enum | `draft, active, inactive, archived` — **only `active` is served** |
| `is_premium` | boolean | default false (Phase 6) |
| `is_general` | boolean | default **true** — false = only servable inside its `question_groups` set |
| `level_id` | FK → `levels` | nullable — **null = any level**; set = served **only** at exactly that level |
| `year` | smallint | nullable — past-paper year |
| `source` | varchar(150) | nullable |
| `tags` | json | nullable |
| `created_by`, `approved_by` | FK → `users` | nullable |
| `approved_at` | timestamp | nullable |
| `served_count`, `correct_count`, `wrong_count` | unsigned int | cached stats |
| `avg_time_ms` | unsigned int | cached |

Indexes — the first is the exact feed query shape and matters most:
`(status, medium, subject_id, grade_id, difficulty)` · `(status, medium, grade_id)` ·
`(subject_id, topic_id)` · `(exam_category_id)` · `(translation_group_id)`

**`payload` by type** — only the two types whose answers are not options:
```jsonc
// match
{ "pairs": [ { "left": "Heart", "right": "Pumps blood" } ] }
// fill_blank
{ "blanks": [ { "position": 1, "accepted": ["180", "one hundred eighty"],
                "case_sensitive": false } ] }
// image_identify - options carry the answers; payload only holds a hint
{ "hint": "The national bird of India" }
```

### `question_options` — MCQ / true-false / image-identify
| Column | Type | Notes |
|---|---|---|
| `question_id` | FK | cascade |
| `body` | text | the option, in the question's medium |
| `is_correct` | boolean | **the answer key lives here**, so several options may be correct |
| `order` | unsigned tinyint | |

Index `(question_id, order)`. **Four options is the norm, not a rule** — two to six are
accepted, validated by `StoreQuestionRequest`. True/false is constrained to exactly two
options with exactly one correct.

### `question_groups` — a passage or a video, then its questions

**Not the `quizzes` table the architecture rules out.** A group owns no attempt, no
paper and no score: it points at questions already in the bank, and answering one runs
through `RecordAnswer` into the same tables as any other answer.

| Column | Type | Notes |
|---|---|---|
| `type` | enum | `quiz, read_and_answer, watch_and_answer` |
| `medium` | enum | `ml, en` — **one medium per group**, like a question |
| `name` | varchar(200) | plain text, in this row's medium — content, not an interface label |
| `description` | text | nullable |
| `reference_text` | longtext | nullable — the passage, for `read_and_answer` |
| `video_url` | varchar(500) | nullable — for `watch_and_answer` |
| `grade_id` | FK | nullable — **null = any class**, same as the bank |
| `subject_id`, `exam_category_id` | FK | nullable |
| `order` | unsigned smallint | display order |
| `is_active` | boolean | may a child open it at all |
| `is_featured` | boolean | default false — promoted to the **home screen** |
| `starts_at`, `ends_at` | timestamp | nullable — a null bound is an open one |
| `created_by` | FK → `users` | nullable |

Indexes `(is_active, medium, grade_id)` · `(starts_at, ends_at)` · `(is_active, order)`.
The icon is a **PNG/WebP** in the Spatie media collection `question-group-icon`, not a
column — the app draws it on its own background, so it needs an alpha channel.

**Photos** (`question-group-photos`, JPEG/PNG/WebP, up to `QuestionGroup::MAX_PHOTOS`)
belong to **`read_and_answer` sets only** — uploading them to another type is refused,
and `QuestionGroup::photos()` returns none for another type, so photos left behind by a
type change are kept but never served. `GET question-groups/{id}` sends them as
`photos: [{id, url}]` in upload order; the app shows one as a picture and several as a
carousel above the passage.

**Subject-wise.** `GET question-groups` takes `?subject_id=` and `?type=`, and every set
carries `subject: {id, name}` (name by Accept-Language) so the app can group the
unfiltered list by subject. The admin listing filters on `subject_id`, `type`, `medium`.

**Special days** are the `quiz` type, played five questions at a time
(`quiz.groups.set_size`). Nothing extra is stored: `Services\Groups\GroupSets` counts the
group's own order off in fives and reads progress from the answers already recorded.

- `GET question-groups/{id}?sets=1` returns only the current set's `questions`, plus `sets`
  (`done` / `current` / `locked`), `report` (total, attended, pending, correct, wrong,
  percent, points) and `certificate`. Without the parameter the answer is the whole list,
  which is what apps released before this expect.
- A question is **attended** once answered, right or wrong. That opens the next set. The
  **certificate is earned only when every question is attended**; after that `questions`
  offers the ones still wrong. Adding a question to a finished day reopens it.
- `GET question-groups/{id}/leaderboard` is the day's own board: each question once, at the
  most points it ever earned, daily quiz answers left out. It is read from the answers and
  cached for a minute - never written to `leaderboard_entries`.
- Every set in `GET question-groups` carries `progress` (total, attended, percent).
- All of it closes with the set: after `ends_at` the page, board and certificate are 404.

**Questions for one set.** From a set's screen, *New question for this group* opens the
question form at `?group=ID`: medium, class, subject and exam tag are copied from the
set, `is_general` is off (served only inside the set), it is appended to the end of the
set's order, and saving returns to the set.

**Live** = active **and** in window **and** the student's medium **and** at or below
their class. `scopeLive()` covers the first two; `QuestionGroupController` applies the
same gate when opening one by id, so guessing an id gets nothing.

`is_featured` is a display choice, not a permission: the home screen asks
`GET question-groups?featured=1` because it can only afford a couple of rows, and the
app's Quizzes screen asks for everything. An unfeatured set is fully playable.

### `question_group_question` — what is in a group
`question_group_id` FK · `question_id` FK · `order`. Unique `(question_group_id,
question_id)`, index `(question_group_id, order)`.

Membership says nothing about whether a question also stands alone in the feed — that
is `questions.is_general`, set deliberately rather than inferred, because most questions
in a plain quiz group are perfectly good on their own.

---

## E. Feed state & answer facts

### `student_question_states` — the repeat rule
| Column | Type | Notes |
|---|---|---|
| `student_id` | FK | cascade |
| `question_id` | FK | cascade |
| `status` | enum | `served, correct, wrong` |
| `attempts`, `wrong_attempts` | unsigned smallint | |
| `served_at` | timestamp | nullable — handed out, unanswered |
| `first_answered_at`, `last_answered_at` | timestamp | nullable |
| `next_review_at` | timestamp | nullable — set when wrong, cleared when correct |
| `retired_at` | timestamp | nullable — set when correct; **excluded from the feed forever** |

Indexes: **unique `(student_id, question_id)`** (the exclusion anti-join) ·
`(student_id, status, next_review_at)` (review query) · `(status, served_at)`
(stale-serve release)

### `question_responses` — append-only, one row per answer ever submitted
| Column | Type | Notes |
|---|---|---|
| `student_id`, `question_id` | FK | |
| `grade_id`, `subject_id`, `topic_id`, `difficulty` | | copied from the question |
| `answer` | json | the raw submission |
| `is_correct` | boolean | |
| `points_awarded` | unsigned smallint | |
| `time_taken_ms` | unsigned int | server-clamped |
| `is_first_attempt` | boolean | |
| `attempt_number` | unsigned smallint | 1 for the first try, 2 for the second… — what the decay multiplier is applied to |
| `is_scored` | boolean | the answer counted toward the **daily cap**. A correct answer scores on any attempt; see below |
| `school_id`, `sub_district_id`, `district_id`, `state_id`, `student_grade_id`, `exam_category_id` | FK nullable | **snapshot at answer time** |
| `answered_at` | timestamp | |

Indexes `(student_id, answered_at)` · `(answered_at)` · `(question_id)` ·
`(subject_id, answered_at)`

The geo/grade snapshot is why historical rankings stay correct when a student changes
school or moves up a class.

`is_scored` is **not** "first attempt only" — that rule is gone. A correct answer earns
points on any attempt, worth less each time
(`config('quiz.scoring.attempt_decay')`, indexed by `attempt_number`). Every multiplier
after the first stays below it, which is what removes any incentive to miss on purpose. `is_scored`
is false only once the student has hit the daily scored-answer cap: the answer still
records and still moves progress, it simply stops paying.

### `student_category_progress` — points, level and streak in categories left behind
`student_id` FK · `exam_category_id` FK · `points_total` · `level` · `streak_current` ·
`streak_best` · `last_activity_date` · `total_answered` · `total_correct` · `total_wrong` ·
`accuracy` · `total_time_ms`. Unique `(student_id, exam_category_id)`.

The same counters as on `students`, which always hold the category the student is on now.
A row exists only for a category the student has **left**: `SwitchCategoryProgress`
(`StudentObserver::updating`, on any change of `exam_category_id`) writes the current
counters here and loads the new category's row, or a fresh start, deleting it. The level
is re-read from the new category's ladder. Coins are not here - they stay with the child.
`quiz:clear-questions --scores` empties it with the rest of the scores.

### `student_subject_progress`
`student_id` FK · `subject_id` FK · `current_difficulty` enum · `answered`, `correct`,
`wrong` · `accuracy` decimal(5,2) · `mastery` decimal(5,2) · `streak_correct` ·
`band_answered`, `band_correct` (rolling promotion window) · `last_activity_at`.
**Unique `(student_id, subject_id)`**

### `student_topic_progress`
Same shape as `student_subject_progress` — `answered`, `correct`, `wrong`, `accuracy`,
`last_activity_at` — keyed on the topic. Powers weak/strong topic analysis.
Unique `(student_id, topic_id)`.

### `plans` / `plan_prices` / `subscriptions` / `payments`

See [subscriptions.md](subscriptions.md) for the columns and the reasoning. Two rules
worth repeating here:

- **Every money column is an unsigned integer of PAISE.** `₹199` is `19900`. No floats,
  no decimals, no arithmetic outside the server.
- **`subscriptions.included_students` is a snapshot**, copied from the plan at purchase
  and never read through it. Changing a plan must not silently change what an existing
  subscriber already paid for, in either direction.

---

## F. Gamification

### `levels`
The curve is in **XP**. A student's level is the highest whose
`xp_required` their `xp_total` has reached, on **their own category's ladder**.
`exam_category_id` FK nullable · `level_number` smallint, **unique `(exam_category_id, level_number)`** · `xp_required` unsigned int ·
 `title` **json¹** ·
`reward` json nullable · `icon`

### `badges`
`code` varchar(50) unique · `name` **json¹** · `description` **json¹** · `icon` ·
`criteria` json (e.g. `{"type":"correct_streak","value":25}`) · `order` smallint ·
`is_active`

### `badge_student`
`student_id` FK · `badge_id` FK · `progress` unsigned int · `earned_at` nullable.
Unique `(student_id, badge_id)` — makes awarding idempotent. `progress` is stored even before
the badge is earned, so the app can show "72 / 100".

### `rewards`
`name` **json¹** · `type` enum(`daily_login`,`weekly`,`milestone`) · `day_index`
tinyint nullable · `payload` json (`{"coins":10,"badge_code":null}` — coins only) ·
`is_active`

### `reward_claims`
`student_id` FK · `reward_id` FK · `claimed_for_date` date · `payload` json.
**Unique `(student_id, reward_id, claimed_for_date)`** — idempotent claiming.

### `banners` — home-screen promotional cards
`exam_category_id` FK nullable — each category has its own · `tag` **json¹** nullable · `title` **json¹** · `subtitle` **json¹** nullable ·
`cta_label` **json¹** nullable · `link_url` varchar(500) nullable · `layout` (`card`/`image`) ·
`tap_animation` varchar(40) nullable, a name the apps draw · `order` smallint ·
`is_active` · `starts_at` / `ends_at` timestamps nullable.
Indexes `(is_active, order)` and `(starts_at, ends_at)`.

The illustration is a **media-library** single-file collection (`banner`), not a column.
There is deliberately **no colour or size column**: the card is drawn by the app
in the house palette, so a banner cannot restyle the home screen. A null date is an open
bound — `scopeLive()` is active *and* inside the window, and it is the only thing the API
serves.

---

## G. Ranking & reporting

### `daily_student_stats` — the rollup fact table
One row per (student, date, exam category, subject), **plus** one per (student, date,
exam category) with `subject_id = 0` meaning "all subjects". Keyed by category so a
same-day switch leaves the morning's points on the old category's boards.

| Column | Type | Notes |
|---|---|---|
| `student_id` | FK | |
| `stat_date` | date | |
| `subject_id` | unsigned bigint | **0 = all subjects** (sentinel, not NULL) |
| `points`, `answered`, `correct`, `wrong` | unsigned int | |
| `time_spent_ms` | unsigned bigint | |
| `student_grade_id`, `exam_category_id`, `school_id`, `sub_district_id`, `district_id`, `state_id` | FK nullable | denormalised at answer time |

Indexes: **unique `(student_id, stat_date, exam_category_id, subject_id)`** ·
`(stat_date, subject_id, school_id)` · `(stat_date, subject_id, district_id)` ·
`(stat_date, subject_id, user_grade_id)`

Written by incremental upsert on every scored answer, so it is always live; the nightly
`RepairDailyStats` job only reconciles. Weekly, monthly, yearly and all-time boards all
aggregate this one table.

### `leaderboard_entries` — materialised rankings
| Column | Type | Notes |
|---|---|---|
| `scope` | enum | `overall, subject, grade, school, sub_district, district, state` |
| `scope_id` | unsigned bigint | **0 when not applicable** |
| `exam_category_id` | unsigned bigint | the category's board; **0 = every category together**, built only while no category exists |
| `subject_id` | unsigned bigint | **0 = all subjects** |
| `grade_id` | unsigned bigint | **0 = all grades** |
| `period` | enum | `daily, weekly, monthly, yearly, all_time` |
| `period_key` | varchar(12) | `2026-07-28`, `2026-W31`, `2026-07`, `2026`, `ALL` |
| `student_id` | FK | |
| `points`, `answered`, `correct` | unsigned int | |
| `accuracy` | decimal(5,2) | |
| `rank` | unsigned int | |
| `computed_at` | timestamp | |

**Unique `(scope, scope_id, exam_category_id, subject_id, grade_id, period, period_key, student_id)`** —
sentinels are `0`, never `NULL`, because MySQL unique indexes do not dedupe NULLs.
Read index `(scope, scope_id, exam_category_id, subject_id, grade_id, period, period_key, rank)`.

### `topper_awards` — permanent archive
`scope`, `scope_id`, `exam_category_id`, `subject_id`, `grade_id`, `period`, `period_key`, `student_id`, `rank`,
`points`, `badge_id` nullable, `awarded_at`.
Unique `(scope, scope_id, exam_category_id, subject_id, grade_id, period, period_key, rank)`.
Written when a period closes, so "March's school topper" stays correct forever even after
leaderboards are rebuilt.

---

## H. Later phases (migrations written in their own phase)

| Phase | Tables |
|---|---|
| 3 — multiplayer | `matches`, `match_participants`, `match_questions`, `match_answers` — reuses the same bank and graders |
| 5 — teacher/parent | `guardian_student`, `teacher_student` |
| 6 — premium | `plans`, `subscriptions`, `payments`, `entitlements` (`is_premium` already exists on `questions`) |
| 7 — AI | `ai_generation_jobs`, `ai_suggestions` |
| 8 — expansion | `content_versions` + sync cursors for offline mode, `audit_logs` |

---

## Relationships

```
states → districts → sub_districts → schools
                                        │
users (account) ──┬── device_tokens     │
                  └── students ─────────┘
                        ├── student_question_states ── questions
                        ├── question_responses ─────── questions
                        ├── student_subject_progress ─ subjects
                        ├── student_topic_progress ─── topics
                        ├── badge_student ──────────── badges
                        ├── reward_claims ──────────── rewards
                        ├── daily_student_stats
                        ├── leaderboard_entries
                        └── topper_awards

grades ─┬─ grade_subject ─ subjects ─ topics
        ├─ exam_category_grade ─ exam_categories
        └─ questions ─ question_options
```
