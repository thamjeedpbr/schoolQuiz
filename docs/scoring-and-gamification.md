# Scoring & gamification

## Points — the ranking currency

`Services\Scoring\PointsCalculator` is the only place points are decided.

| Difficulty | Base points |
|---|---|
| easy | 5 |
| medium | 10 |
| hard | 15 |

- **Wrong = 0.** No negative marking — this matches the LSS/USS exam format.
- **Correct = always something**, even on a later attempt — see the decay table below.
- An optional speed bonus applies when the answer arrives well inside the expected time.
- `questions.points` overrides the difficulty default when set.

### A second chance still scores — for less

A correct answer **always earns points, on any attempt**, but the value decays each time:

| Attempt | Multiplier | Hard question worth 20 |
|---|---|---|
| 1st | 1.00 | 20 |
| 2nd | 0.60 | 12 |
| 3rd | 0.40 | 8 |
| 4th and beyond | 0.25 | 5 |

`min_points` (default 1) means a correct answer is never worth nothing, however many tries
it took. `attempt_number` on `question_responses` records which try it was.

**The decay is what keeps the leaderboards honest.** Because a retry is always worth less
than getting it right first time, a student who deliberately answers wrong can only lose
points — there is no farming strategy to close off. That is why the rule can be generous
without being exploitable, and why **every multiplier after the first must stay strictly
below the one before it**. The first attempt is 1.0 by definition; if any later value
reached 1.0 the safeguard would be gone.

Alongside it:

- a configurable **daily scored-answer cap** (`config('quiz.scoring.daily_cap')`) —
  answers past it still teach and still update mastery, they just stop earning
- server-measured timing, so a client cannot claim an impossible speed bonus
- the speed bonus is **first-attempt only**: it rewards knowing the answer, not having
  seen the question before

### Revision, once the bank is empty

A question answered correctly is retired and never served again *while unanswered
questions remain*. Once a student has finished everything, `ServeQuestions` hands
retired questions back at random, flagged `is_revision` — a dead end teaches nothing.

**Those answers score.** They are recorded like any other and the student's total goes
up. What makes that safe is that revision **continues the attempt count rather than
restarting it**: a question answered right first time is on attempt 2 the first time it
is revised, so the same table above applies and every pass is worth less than the last.

| Pass over one easy question (5 points) | Attempt | Points |
|---|---|---|
| first time, answered correctly | 1 | 5 |
| revised once | 2 | 3 |
| revised twice | 3 | 2 |
| every revision after that | 4+ | 1 |

Looping a single question therefore converges on `min_points` rather than paying full
price for ever, and the daily cap bounds the day's total. Two things deliberately do
**not** happen on a revision answer:

- **The question stays retired**, however it is answered. Revision is practice, not a
  second chance to get it wrong — un-retiring on a slip would set the revision pool and
  the review ladder fighting over the same rows.
- **`questions.correct_count` / `wrong_count` / `avg_time_ms` are not touched.** The
  admin's question-quality report asks "do students get this right first time", and
  practice repeats would flatter every question in the bank.

`config('quiz.feed.revise_when_exhausted')` switches revision off entirely, in which case
the feed returns `NO_QUESTIONS_AVAILABLE` instead.

## XP — the level currency

Points decide the leaderboards; **XP decides the level and nothing else**. Both come from
answers alone (daily rewards pay coins). `Services\Scoring\XpCalculator` is the only place
XP is decided, from `config('quiz.xp')`:

| Attempt | Right | Wrong |
|---|---|---|
| 1st | 10 | 2 |
| 2nd | 6 | 1 |
| 3rd | 4 | 1 |
| 4th and beyond | 3 | 1 |

- The multipliers are the same `attempt_decay` as points.
- A **new question** right first time is worth `new_question_multiplier` (2×) - 20 XP.
- The daily scoring cap and the daily quiz multiplier are for points; XP ignores both.
- `question_responses.xp_awarded` is the record, `students.xp_total` the running total for
  the category the student is on (others wait in `student_category_progress`).

## Levels

`levels` holds one ladder per exam category: `level_number`, `xp_required`, `title`,
`reward`. Read it through `Services\Levels\LevelLadder`.

- **Only an administrator moves a threshold.** Adding questions does not. (Until December
  2026 a level could be on "Auto", costed from the questions pinned below it; adding 800
  questions to early levels then pushed level 9 thousands away from a child on level 8.)
- **There is no top.** Past the last row every level costs System → Settings → Levels
  (`level_endless_step`, default 2,600). Such a level has a number and no title.
- **A level is never taken back.** `RecalculateLevel` only ever raises it. If a level is
  made dearer, `LevelLadder::standing()` measures progress from the level the student holds.
- The panel refuses a threshold out of order with its neighbours: because levels are never
  taken back, a typo would lift children for good. To raise several, start from the top.

`GET /me/progress` returns `xp_into_level`, `xp_for_next` and `xp_to_next`; the bar's length
is `into + to_next`. The same figures are repeated as `points_into_level`, `points_for_next`,
`points_to_next`, `points_required` and `points_to_unlock` for app builds that read those
names - they are XP. Drop them once no such build is in use.

### New questions

`questions.first_live_at` is stamped once, the first time a question is both published and
verified. It is **new to a student** for `quiz.feed.new_question_days` (14) after that, if it
went live after they joined. `GET /me/journey` counts the unanswered ones in all and on each
level already reached; `feed/next?new=1` serves exactly those, and `feed/next?level=N` serves
a level's new ones first.

## Streaks

Tracked on `students` (`streak_current`, `streak_best`, `last_activity_date`),
keyed off `PeriodKey::day()` so streaks, daily rewards and daily leaderboards all agree
on where a day starts.

`UpdateStreak` runs on every answer: answering again the same day changes nothing, a gap
of exactly one day extends the run, and a longer gap starts it over — but `streak_best`
remembers the high-water mark.

## Badges

`badges.criteria` is JSON evaluated by `Actions\EvaluateBadges` after every answer:

```jsonc
{ "type": "correct_streak",     "value": 25 }
{ "type": "subject_mastery",    "subject_code": "MATHS", "value": 80 }
{ "type": "total_correct",      "value": 500 }
{ "type": "daily_streak",       "value": 7 }
{ "type": "total_points",       "value": 20000, "after_level": 15 }
{ "type": "topper",             "scope": "school", "period": "monthly" }
```

`badge_student` carries `progress` as well as `earned_at`, so `GET /me/badges` returns the
whole set with "72 / 100" progress on the ones still to come, not just what has been
earned. Unique `(student_id, badge_id)` makes awarding idempotent, and a badge is announced
in `badges_earned` on exactly one answer — the one that earned it.

Adding an achievement is a row, not a deploy.

`after_level` can be added to any badge: it cannot be earned until that level is
**finished** (the student is above it, or on it when the curve ends there). The eight
seeded score badges - Super Hero, the vehicles, Quiz Legend - open after level 15, so
they need a curve of at least 15 levels. `GET /me/badges` sends `after_level` and
`locked` for the app to draw the padlock.

Streaks are still counted, because the daily reward and older app versions read them,
but no screen shows one and the two streak badges are switched off.

## Rewards

`rewards` covers `daily_login`, `weekly` and `milestone` types, each with a JSON payload
(`{"coins": 10, "badge_code": null}`). Rewards pay coins only — never points, so
opening the app every day cannot move a leaderboard or a level.

A badge and a reward may each carry one uploaded picture (`Models\Concerns\HasIconImage`), sent as
`icon_url`, downscaled. Null is normal: the app then draws the badge's emoji (`icon`), or its own
reward artwork.

Claiming is idempotent through **unique `(student_id, reward_id, claimed_for_date)`** on
`reward_claims` — a double-tapped claim button cannot double-award. A second attempt
returns `REWARD_ALREADY_CLAIMED`.

## The single award path

Everything above hangs off one event, so the feed, a review question and any future
multiplayer answer all progress identically:

`RecordAnswer` is that path. Everything below happens inside **one transaction**, so a
student can never end up with points but no progress, or a badge awarded against a
response that was rolled back:

```
RecordAnswer
   ├── write question_responses      (the permanent record)
   ├── update student_question_states (whole translation group)
   ├── update students               (points, counters, accuracy)
   ├── update questions              (cached served/correct/wrong stats)
   ├── UpdateProgress                (subject + topic mastery, difficulty band)
   ├── UpdateStreak
   ├── RecalculateLevel              -> level_up flag
   └── EvaluateBadges                -> badges_earned
```

Badges run last because several of them read counters and the streak this same answer
just moved. A new reward mechanic belongs here — never as a branch inside a controller.

## Configuration

```php
// config/quiz.php
'scoring' => [
    'points' => ['easy' => 5, 'medium' => 10, 'hard' => 15],
    'wrong_points' => 0,
    'attempt_decay' => [1.0, 0.6, 0.4, 0.25],  // first is 1.0; keep the rest descending
    'min_points' => 1,                          // a correct answer is never worth nothing
    'speed_bonus' => ['enabled' => true, 'within_ms' => 8000, 'bonus' => 2],
    'daily_cap' => 300,                         // scored answers per student per day
],
'xp' => ['correct' => 10, 'wrong' => 2, 'new_question_multiplier' => 2],
```
