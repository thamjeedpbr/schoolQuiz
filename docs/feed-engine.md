# Feed engine — how questions reach a student

This is the heart of the product. There are **no quizzes**: one bank, one feed.

## Rules

0. A student is served **only their own exam category's questions** (`exam_category_id`),
   before any other rule applies - in the feed, revision, level replay, the Fix-it Box,
   groups, the daily quiz and WhatsApp. A question with no category belongs to the
   default category (lowest `order`, LSS), never to every category; see
   `ExamCategory::narrow()` and [`exam-tracks-plan.md`](exam-tracks-plan.md).
   `RecordAnswer` refuses another category's question even if it was served before
   the student switched.
1. A student in grade *N* is eligible for questions of **all grades ≤ N**. A grade-6
   student sees grades 1–6 — old content stays available for revision. In a category
   **without classes** (`exam_categories.uses_grades` false - PSC, CAT) there is no class
   limit: `Student::classLimit()` is null, and the pool, `Question::availableTo`, groups
   and the daily quiz all skip the class condition. A class the student may still have
   on record is kept for switching back, and ignored.
2. Only `questions.status = 'active'` is ever served.
3. Only questions whose `medium` matches the student's `medium_preference` are served.
   The Malayalam and English versions of a question are separate rows; a student sees only
   their own medium. Answering one retires its whole `translation_group_id`, so a student
   who switches medium never meets the same question again.
4. The feed returns **one question per request**. The student answers it, sees whether
   they were right, then asks for the next. `config('quiz.feed.default_limit')` and
   `max_limit` raise that to a batch if the app ever wants to prefetch.
5. Questions come out **ordered easy → hard**, randomised *within* a difficulty band.
6. A question answered **correctly is retired** — never served to that student again.
7. A question answered **wrongly returns later**, repeatedly, until it is answered
   correctly.

## The state machine — `student_question_states`

One row per (student, question), unique on `(student_id, question_id)`.

```
        served ──answer correct──▶ correct   (retired_at set — terminal, never served again)
          ▲   └─answer wrong─────▶ wrong     (next_review_at set)
          │                          │
          └──────── re-served when next_review_at <= now() ────┘

    stale serve (older than the grace window) ──▶ row released back to the pool
```

| Status | Meaning |
|---|---|
| `served` | handed to the client, not yet answered — blocks duplicate serving |
| `correct` | retired; `retired_at` set; permanently excluded from the feed |
| `wrong` | due to return; `next_review_at` set |

## Selection — `Actions\ServeQuestions`

1. **Build the pool**
   ```sql
   FROM questions q
   LEFT JOIN student_question_states s
          ON s.question_id = q.id AND s.student_id = ?
   WHERE q.status = 'active'
     AND q.medium = :student_medium
     AND q.grade_id IN (:grades_up_to_student_grade)
     AND q.subject_id = :subject          -- or IN (student's subjects) when unfiltered
     AND (
           s.id IS NULL                                            -- never seen
        OR (s.status = 'wrong' AND s.next_review_at <= NOW())      -- due review
         )
     AND NOT (s.status = 'served' AND s.served_at > NOW() - :grace)
   ```
   The `unique (student_id, question_id)` index makes this anti-join cheap; the
   `(status, medium, subject_id, grade_id, difficulty)` index on `questions` covers the rest.

When every eligible question has been answered, the feed does **not** stop. It
hands back already-retired questions at random, flagged `is_revision`. A dead end
teaches nothing.

Those answers are **recorded and scored like any other repeat attempt** — the
student's total goes up, so practice is worth doing — but the attempt count
carries on rather than restarting, so every pass over the same question is worth
less than the last: 60%, 40%, then 25% of its value for ever after, never below
`min_points`. That decay is what stops a bank of two hundred retired questions
becoming a points farm; the daily scoring cap bounds the rest. Revision answers
keep the streak alive and feed the rollup like any other.

Two things deliberately do not happen. The question **stays retired** whatever is
answered this time — revision is practice, not a second chance to get it wrong,
and un-retiring on a slip would set the revision pool and the review ladder
fighting over the same rows. And the question's own **cached stats are not
touched**: the admin's question-quality report asks "do students get this right
first time", which practice repeats would flatter.

A question with **no class** (`grade_id` null) is always eligible, whatever the
student's own class. General knowledge, current affairs and reasoning are not pitched
at a year group, and forcing them into one would either hide them from younger
students or mean storing the same row ten times.

2. **Mix in due reviews** — roughly one question in three is a previously wrong one coming
   back (`config('quiz.feed.review_ratio')`), oldest due first. Serving one at a time, the
   turn rotates off the student's answered count, so a student with a backlog still keeps
   seeing new material. If nothing new is left, a due review is served anyway rather than
   reporting the subject finished.

3. **Fill remaining slots** from the student's `current_difficulty` band for that subject
   (`student_subject_progress`), ordered by difficulty level ascending and randomised within
   the band (`ORDER BY difficulty_level, RAND()`). If the bank grows past ~100k rows this
   switches to a random-offset/keyset strategy — `RAND()` is fine at current scale.

4. **Fallback ladder** when the band is empty:
   `current band → next band up → any band → reviews only → NoQuestionsAvailableException`
   (`error_code: NO_QUESTIONS_AVAILABLE`), so the app can show "you've finished everything
   in this subject" rather than an empty screen.

5. **Reserve** each served question: upsert a `served` state row with `served_at`. This
   prevents the same question being handed out twice to concurrent requests.
   `ReleaseStaleServes` (scheduled) clears `served` rows older than the grace window
   (default 30 minutes) back into the pool, so abandoned questions are not lost.

The response uses `FeedQuestionResource` — **no `is_correct`, no `explanation`**.

## Answering — `Actions\RecordAnswer`

```
POST /api/v1/answers   { question_id, answer, time_taken_ms }
```

1. Load the `served` state row. Missing or expired → `SERVE_EXPIRED`.
   Already `correct` → `QUESTION_ALREADY_ANSWERED`.
2. Grade via `Grading\GraderFactory` — one grader per question type, all returning a
   simple correct/incorrect plus normalised answer data.
3. Write an append-only `question_responses` row, snapshotting the student's grade,
   school, sub-district, district and state **at answer time**, so historical rankings
   stay correct after a school change or promotion.
4. Update `student_question_states` — for **every question in the translation group**, so the
   Malayalam and English versions retire together:
   - correct → `status = 'correct'`, `retired_at = now()`, `next_review_at = null`
   - wrong → `status = 'wrong'`, `wrong_attempts++`,
     `next_review_at = now() + ladder[wrong_attempts]`
5. Update everything that depends on it, in the same transaction: points, level, streak,
   subject/topic progress, difficulty band, daily-stats rollup and badges.
6. Respond with `AnsweredQuestionResource`: correct/wrong, the correct answer, the
   explanation, points, level-up and any badges earned.

## Answer formats by type

```jsonc
// mcq / image_identify   → chosen option id
{ "option_id": 42 }
// true_false             → chosen option id (options are seeded True/False)
{ "option_id": 7 }
// match                  → left index → right index
{ "pairs": { "0": 2, "1": 0, "2": 1 } }
// fill_blank             → blank position → text
{ "blanks": { "1": "കേരളം" } }
```

`ValidAnswerFormat` validates the shape per type before the grader ever runs.

## Difficulty progression — `Actions\UpdateProgress`

Promotion is not a separate step: it happens inside the same action that records
progress for an answer, because a band change is a consequence of the answer and must
land in the same transaction.

Tracked per (student, subject) in `student_subject_progress` using a rolling window
(`band_answered`, `band_correct`):

- **Promote** `easy → medium → hard` when the last `promote_window` answers in the band
  are at least `promote_accuracy` correct (defaults: 10 answers, 75%).
- **Demote** on a sustained drop below `demote_accuracy` (default 40%) over the same
  window, so a struggling student is not stranded on hard questions.
- The window resets on every band change.

## Review ladder — `Actions\ScheduleReview`

`next_review_at = now() + config('quiz.review.ladder')[wrong_attempts]`

Default ladder: **1h → 6h → 1d → 3d → 7d**, with the final interval repeating. Answering
correctly on review retires the question permanently.

## Everything tunable

```php
// config/quiz.php
'feed' => ['default_limit' => 1, 'max_limit' => 1, 'review_ratio' => 0.34,
           'serve_grace_minutes' => 30],
'difficulty' => ['promote_window' => 10, 'promote_accuracy' => 75,
                 'demote_accuracy' => 40],
'review' => ['ladder' => ['1 hour', '6 hours', '1 day', '3 days', '7 days']],
```
