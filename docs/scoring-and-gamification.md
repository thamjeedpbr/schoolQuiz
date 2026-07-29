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
without being exploitable, and why the multipliers must stay below 1.0.

Alongside it:

- a configurable **daily scored-answer cap** (`config('quiz.scoring.daily_cap')`) —
  answers past it still teach and still update mastery, they just stop earning
- server-measured timing, so a client cannot claim an impossible speed bonus
- the speed bonus is **first-attempt only**: it rewards knowing the answer, not having
  seen the question before

## XP — the progression currency

XP is separate from points: points decide rankings, XP decides levels. XP is awarded for
answering (correct or not, at different rates), streaks, daily rewards and badges.

`xp_transactions` is an **append-only ledger** — `student_profiles.xp_total` is a cached
sum that can always be rebuilt from it. When XP and the cache disagree, the ledger wins.

## Levels

`levels` holds the curve: `level_number`, `xp_required`, `title`, `reward`. On every XP
award, `AwardXp` re-evaluates the student's level and returns a `level_up` flag in the
answer response so the app can celebrate immediately.

## Streaks

Tracked on `student_profiles` (`streak_current`, `streak_best`, `last_activity_date`),
keyed off `PeriodKey::day()` so streaks, daily rewards and daily leaderboards all agree
on where a day starts.

## Badges

`badges.criteria` is JSON evaluated by `Actions\EvaluateBadges` after every answer:

```jsonc
{ "type": "correct_streak",     "value": 25 }
{ "type": "subject_mastery",    "subject_code": "MATHS", "value": 80 }
{ "type": "total_correct",      "value": 500 }
{ "type": "daily_streak",       "value": 7 }
{ "type": "topper",             "scope": "school", "period": "monthly" }
```

`badge_user` carries `progress` as well as `earned_at`, so the app can show partial
progress toward a badge, and unique `(user_id, badge_id)` makes awarding idempotent.

## Rewards

`rewards` covers `daily_login`, `weekly` and `milestone` types, each with a JSON payload
(`{"xp": 50, "coins": 10, "badge_code": null}`).

Claiming is idempotent through **unique `(user_id, reward_id, claimed_for_date)`** on
`reward_claims` — a double-tapped claim button cannot double-award. A second attempt
returns `REWARD_ALREADY_CLAIMED`.

## The single award path

Everything above hangs off one event, so the feed, a review question and any future
multiplayer answer all progress identically:

```
RecordAnswer ──▶ QuestionAnswered
                    ├── AwardPoints           (decayed by attempt, daily cap)
                    ├── AwardXp               (+ level re-evaluation)
                    ├── UpdateStreak
                    ├── UpdateSubjectProgress (+ UpdateTopicProgress)
                    ├── AdvanceDifficulty
                    ├── ScheduleReview
                    ├── RollupDailyStats      (incremental upsert)
                    └── EvaluateBadges
```

If a new reward mechanic is added, it becomes another listener here — never a branch
inside a controller.

## Configuration

```php
// config/quiz.php
'scoring' => [
    'points' => ['easy' => 5, 'medium' => 10, 'hard' => 15],
    'wrong_points' => 0,
    'attempt_decay' => [1.0, 0.6, 0.4, 0.25],  // keep every value below 1.0
    'min_points' => 1,                          // a correct answer is never worth nothing
    'speed_bonus' => ['enabled' => true, 'within_ms' => 8000, 'bonus' => 2],
    'daily_cap' => 300,                         // scored answers per student per day
],
'xp' => ['correct' => 10, 'wrong' => 2, 'daily_reward' => 50],
```
