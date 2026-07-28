# Scoring & gamification

## Points — the ranking currency

`Services\Scoring\PointsCalculator` is the only place points are decided.

| Difficulty | Base points |
|---|---|
| easy | 5 |
| medium | 10 |
| hard | 15 |

- **Wrong = 0.** No negative marking — this matches the LSS/USS exam format.
- An optional speed bonus applies when the answer arrives well inside the expected time.
- `questions.points` overrides the difficulty default when set.

### Only the first attempt scores

`question_responses.is_scored` is true only on a question's **first** attempt by that
student. A question answered wrong and later answered right awards **0 points** the second
time — it still updates mastery, streaks and progress, but not the leaderboard.

This is deliberate and load-bearing. Without it, any student could farm the rankings by
answering deliberately wrong and then correcting, since wrong questions are re-served by
design. Alongside it:

- a configurable **daily scored-answer cap** (`config('quiz.scoring.daily_cap')`)
- server-measured timing, so a client cannot claim an impossible speed bonus

Do not "fix" this rule without replacing the protection it provides.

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
                    ├── AwardPoints           (first attempt only, daily cap)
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
    'speed_bonus' => ['enabled' => true, 'within_ms' => 8000, 'bonus' => 2],
    'daily_cap' => 300,            // scored answers per student per day
    'first_attempt_only' => true,  // do not disable without a replacement guard
],
'xp' => ['correct' => 10, 'wrong' => 2, 'daily_reward' => 50],
```
