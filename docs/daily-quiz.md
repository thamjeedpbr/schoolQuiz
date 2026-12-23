# Daily quiz

One fixed set of questions a day, the same for every student in an exam category,
class and medium (in a category without classes, the whole category and medium). Each question in it is answered **once**, right or wrong; when every
question is answered, the day's quiz is done. A right answer earns **double**
its ordinary value.

## Why this is allowed

The product rule is "there are no quizzes" — one bank, one feed. The daily quiz
is the single, deliberate exception, and it is narrow:

- It is a **shared daily event**, which the feed cannot express: the feed is
  personal by design (what *this* child has retired, their level, their plan).
- It owns a set and a "done today" record. It does **not** own a score of its
  own that competes with the leaderboards — its answers go into
  `question_responses` like any other, so every leaderboard, streak, badge and
  level includes them.
- It does **not** touch `student_question_states`. Answering a daily question
  neither retires it from the child's feed nor puts it on their review ladder.

If a second "quiz-like" feature is proposed, it should build on question groups
or the feed, not extend this.

## Tables

| Table | What it holds |
|---|---|
| `daily_quizzes` | one row per `(date, exam_category_id, grade_key, medium)` — unique. `grade_id` is null in a category without classes; `grade_key` is the class or `0`, kept by the model, because MySQL unique indexes do not deduplicate NULLs |
| `daily_quiz_question` | the set, with `position` |
| `daily_quiz_answers` | one row per `(daily_quiz_id, student_id, question_id)` — unique; links the `question_responses` row |

`date` is `PeriodKey::day()`, the same "today" as every other daily figure.

## Building the set — `ResolveDailyQuiz`

The first request of the day for a class and medium builds the set; everyone
after that gets the same one. Two concurrent first requests both try to insert,
the unique index lets one win, and the other reads the winner's set.

Chosen from the student's exam category's published, verified questions in the
medium (or with no medium), narrowed by that category's **rules** (below). The
student's own class first, topped up as the rules allow. In a category without
classes, the whole category's pool. Subjects are taken in turn, then the set is
ordered easy → hard.

### The rules

Panel: Content → **Daily quiz**, for the working category. Saved in
`exam_categories.daily_quiz_rules` (JSON); null means the defaults. Read through
`Support\DailyQuizRules`, and the pool through `Services\DailyQuiz\DailyQuizPool`,
which the screen's counts use too.

| Rule | Default |
|---|---|
| Questions a day (1–20) | `quiz.daily_quiz.size` |
| Subjects | all (the unticked ones are stored, so a new subject is in) |
| Difficulty, question types | all |
| Classes | own, then lower and class-less; or own only; or also higher |
| Premium, level-pinned, group-only, photo questions | left out |

Allowing premium, level-pinned or group-only questions does not make the set
differ between children - it shows them to everyone. Sets already built today do
not change. Only administrators may save the rules.

A student who has answered anything today **keeps that set** until midnight, even
if their class or medium changes - otherwise switching would open a second quiz
on the same day.

A student with no class (in a category that uses classes), or with nothing in the
bank, gets `NO_DAILY_QUIZ`.

## Answering — `RecordDailyQuizAnswer`

- Refuses a question not in today's set (`NOT_IN_DAILY_QUIZ`) and a second
  answer to one (`DAILY_QUIZ_ALREADY_ANSWERED`, also enforced by the unique
  index).
- Spends the lapsed-family allowance (`AssertAnswerAllowance`) and the daily
  scoring cap like any other answer.
- Points: the question's first-attempt value, **no speed bonus** (the set is not
  timed), times `quiz.daily_quiz.points_multiplier` on a right answer. Wrong
  answers earn `wrong_points` (0).
- `attempt_number` / `is_first_attempt` reflect the child's real history with
  the question, since the set may contain one they met in the feed.
- Writes the response, counters, progress, streak, daily rollup, level and
  badges through the same helpers as `RecordAnswer`. Question stats are not
  updated.

## Open to everyone, once a day

Every child has it, paid or not. `Plan::allows()` answers yes for `daily_quiz` on
every plan, so no tick-box can take it away; the plan form shows it ticked and fixed.

Once today's is done, every place that leads to it says so and counts down to
`next_quiz_at` (midnight, India): the play screen, the home screen's card and the
Quizzes tile in the web and Flutter apps, and WhatsApp - where a message cannot
tick, so the time left ("5 hours 20 minutes") is worked out each time it is sent.

## Configuration

```php
'daily_quiz' => [
    'size' => 5,
    'points_multiplier' => 2,
],
```

## Linking to it

In the app the daily quiz is `/app/play?daily=1`. Plain `/app/play` is the endless
feed, so a home-screen banner that promises the daily quiz must carry `?daily=1`.

A push does it with the destination `daily_quiz`. The built-in reminder to families who
have not finished today's set is described in
[push-notifications.md](push-notifications.md#the-daily-quiz-reminder).

## API

See [api.md](api.md): `GET /daily-quiz`, `POST /daily-quiz/answers`.
