# API reference

Base path `/api/v1`. All responses use the envelope described in
[conventions.md](conventions.md). Auto-generated OpenAPI + HTML docs (Scribe) live at
`/docs` once the app is running.

Auth is **Sanctum bearer tokens**: `Authorization: Bearer <token>`.
Language: send `Accept-Language: ml` or `en`; otherwise the user's `medium_preference`
applies, falling back to `ml`.

## Public

| Method | Path | Notes |
|---|---|---|
| POST | `/auth/register` | name, password, grade_id, optional email/phone, optional `school_id` **or** `school_name_other`, optional `medium_preference` (`ml` / `en`, defaults `ml`) |
| POST | `/auth/login` | email or phone + password → token |
| POST | `/auth/logout` | revokes the current token |
| GET | `/auth/me` | current user + profile |
| POST | `/auth/forgot-password`, `/auth/reset-password` | |
| GET | `/catalog/grades` | |
| GET | `/catalog/exam-categories` | LSS / USS / NMMS with the classes that define each |
| GET | `/catalog/mediums` | Malayalam / English, each labelled in its own language |
| GET | `/catalog/states` | |
| GET | `/catalog/districts?state_id=` | |
| GET | `/catalog/sub-districts?district_id=` | |
| GET | `/catalog/schools?search=&district_id=&sub_district_id=` | paginated dropdown; `search` matches English name, Malayalam name and school code |

School is **optional** at registration — a student may send neither `school_id` nor
`school_name_other`.

## Student — `auth:sanctum` + role `student`

| Method | Path | Notes |
|---|---|---|
| GET | `/catalog/subjects` | subjects across grades 1…my grade |
| GET | `/feed/next?subject_id=` | **One question.** Answer it, then call again for the next. **Never contains `is_correct` or `explanation`.** `NO_QUESTIONS_AVAILABLE` when the pool is exhausted |
| POST | `/answers` | `{question_id, answer, time_taken_ms}` |
| GET | `/me/progress` | points, XP, level (with `xp_to_next` for the bar), streak, totals, per-subject mastery |
| GET | `/me/stats?period=weekly` | answered / correct / accuracy / time |
| GET | `/me/review` | wrong questions due for re-practice |
| GET | `/me/badges` | every badge with `progress` / `target` / `percent`, earned or not |
| GET | `/me/rank?period=weekly&subject_id=` | rank in **every** scope in one call |
| PATCH | `/me/profile` | change class, school, medium, or exam category. Setting `exam_category_id` locks it; sending `null` returns to automatic derivation from the class |
| GET | `/leaderboards?scope=&period=&subject_id=&grade_id=` | |
| GET | `/toppers?scope=&period=` | |
| GET | `/rewards` | the daily-login cycle, today's position and whether it is still unclaimed |
| POST | `/rewards/daily/claim` | grants today's XP and coins; idempotent per day, a repeat returns `REWARD_ALREADY_CLAIMED` |
| POST | `/devices` | register an FCM token |
| GET | `/notifications` · POST `/notifications/{id}/read` | |

### `POST /answers`

```jsonc
// request
{ "question_id": 812, "answer": { "option_id": 42 }, "time_taken_ms": 6400 }

// response
{ "success": true, "message": "Answer recorded", "data": {
    "is_correct": true,
    "correct": { "option_ids": [42] },
    "explanation": "…",
    "points_awarded": 10, "xp_awarded": 10, "scored": true,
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

## Admin — `auth:sanctum` + role `admin` or `content_editor`, under `/api/v1/admin`

| Resource | Extra actions |
|---|---|
| `/states`, `/districts`, `/sub-districts` | |
| `/schools` | `POST /schools/import` (xlsx/csv) |
| `/grades`, `/subjects`, `/topics`, `/exam-types` | |
| `/questions` | `POST /questions/{id}/activate`, `POST /questions/{id}/link-translation`, `POST /questions-bulk-status` |
| `/users`, `/badges`, `/rewards`, `/levels` | |
| `GET /enums` | every enum with labels, for admin dropdowns |
| `GET /dashboard/stats` | |
| `GET /reports/{students,subjects,schools,districts,toppers,question-quality}` | |

### Creating a question

A question is written in one medium. Post the Malayalam version and the English version as
two separate questions, then link them so a student never meets both.

```jsonc
POST /api/v1/admin/questions
{
  "medium": "ml",                  // ml | en
  "grade_id": 4, "subject_id": 3,
  "type": "mcq",                   // mcq | true_false | image_identify | match | fill_blank
  "difficulty": "easy",            // easy | medium | hard
  "body": "കേരളത്തിന്റെ തലസ്ഥാനം ഏതാണ്?",
  "explanation": "തിരുവനന്തപുരമാണ് കേരളത്തിന്റെ തലസ്ഥാനം.",
  "exam_category_id": 1,           // optional tag, e.g. LSS past paper
  "options": [                     // 2-6 options; four is the norm
    { "body": "തിരുവനന്തപുരം", "is_correct": true },
    { "body": "കൊച്ചി",        "is_correct": false },
    { "body": "കോഴിക്കോട്",    "is_correct": false },
    { "body": "തൃശൂർ",         "is_correct": false }
  ]
}

POST /api/v1/admin/questions/{malayalamId}/link-translation
{ "question_id": 42 }              // the English twin - must be a different medium
```

`is_correct` is per option, so multiple-correct questions need no schema change.
True/false is constrained to exactly two options with exactly one correct.
`match` and `fill_blank` send no options — their answers go in `payload`.

New questions start as `draft`; `POST /questions/{id}/activate` publishes one and
`POST /questions-bulk-status` publishes a batch. Deleting archives rather than removes, so
past answers and question-quality stats survive.

Admin question endpoints return `AdminQuestionResource` — the full answer key, the
explanation and usage stats. The student-facing feed uses a resource that has no such
fields at all.

## Listing conventions

Every list endpoint is paginated and driven by `spatie/laravel-query-builder`:

```
?page=2&per_page=25&sort=-created_at&filter[subject_id]=3&filter[status]=active
&include=subject,topic
```

Allowed filters, sorts and includes are declared per model, so unlisted parameters are
rejected rather than silently ignored.

## Error codes

| `error_code` | Status | When |
|---|---|---|
| `VALIDATION_ERROR` | 422 | invalid input; `errors` holds field messages |
| `UNAUTHENTICATED` | 401 | missing/expired token |
| `FORBIDDEN` | 403 | wrong role |
| `NOT_FOUND` | 404 | |
| `TOO_MANY_REQUESTS` | 429 | rate limited |
| `NO_QUESTIONS_AVAILABLE` | 404 | the student has exhausted the pool for that subject |
| `QUESTION_ALREADY_ANSWERED` | 409 | already answered correctly and retired |
| `SERVE_EXPIRED` | 409 | the serve grace window elapsed — re-fetch the feed |
| `DAILY_LIMIT_REACHED` | 429 | daily scored-answer cap hit; answers still record, points do not |
| `REWARD_ALREADY_CLAIMED` | 409 | |
| `SERVER_ERROR` | 500 | |
