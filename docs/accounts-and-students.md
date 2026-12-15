# Accounts and students

**An account is not a student.** One login holds one or more students — a parent
with three children, or an older student with just themselves.

```
users (account)          credentials only: name, email, phone, password, status
  └── students           class, school, medium, exam category, points, XP, answers
```

Everything about learning belongs to the **student**: class, school, medium, exam
category, every answer, every point and every ranking. The account holds credentials
and nothing else. Administrators are accounts too — they simply have no students.

Registration always creates **exactly one student**, so a single-child account can
start answering immediately.

> **One account, one student.** `quiz.subscription.max_students` is `1`, so
> `POST /students` answers `STUDENT_LIMIT_REACHED` on every plan and the apps show no
> "Add student". Families that already had more keep them all and can still switch;
> nothing was deleted. Setting it to `null` goes back to slots per plan. The model
> below is unchanged either way.

## Which student is a request acting as?

**The token carries it.** `personal_access_tokens.student_id` binds a token to one
child, and `Support\CurrentStudent` reads it from there.

That is deliberate. An id in a header or a request body could be swapped for a
sibling's, and then *every* endpoint would have to remember to check ownership — one
forgotten check and one child reads another's data. Here there is nothing to check,
because there is nothing to tamper with.

| Token | Can do |
|---|---|
| student-scoped | everything: feed, answers, progress, rewards, leaderboards |
| account-level | list students, add one, switch to one; register a device and read the inbox. Anything that acts *for a child* returns `NO_STUDENT_SELECTED` |

Devices and the inbox sit on the account side deliberately: a device is shared by the
whole family, and a notification is delivered to the person holding the phone. Which
child a notification concerns is in its payload.

Login returns a token **already bound to the default student**, so the common case —
one login, one child — needs no extra round trip.

## Switching child

```jsonc
POST /api/v1/students/{id}/token
→ { "token": "…", "student": { "id": 7, "name": "Kiran", … } }
```

The previous token stays valid. A shared tablet can therefore keep a separate
session per child rather than fighting over one "currently selected" flag.

## Endpoints

| Method | Path | Notes |
|---|---|---|
| GET | `/students` | every child with their progress — the family dashboard |
| POST | `/students` | add a child |
| GET | `/students/{id}` | one child |
| PATCH | `/students/{id}` | change class, school, medium, exam category |
| DELETE | `/students/{id}` | remove a child; refuses the last one (`LAST_STUDENT`) |
| POST | `/students/{id}/token` | switch — returns a token bound to that child |
| POST | `/students/{id}/default` | which child the app opens on |

Every one of these checks the child belongs to the caller's account. That is the
**only** place ownership is enforced, because everywhere else the student arrives on
the token.

## What is per-student, not per-account

Each child keeps their own:

- class, school and therefore their own school/district/state boards
- **medium** — two children on one login can study in different languages, and
  `catalog/subjects` renders in whichever child the token is acting as
- exam category, derived from their own class
- difficulty band per subject, review schedule and retired questions
- points, XP, level, **streak** and daily reward claim
- badges and every leaderboard placing

A question retired for one child is still served to a sibling who has not seen it —
one child's history must never shrink another's pool.

## Registration

Names (`name`, `student_name`, `school_name_other`) are **English capitals only**:
`RegisterRequest` uppercases them and refuses any other script. The apps do the same as
the child types. Email and password are never re-cased.

```jsonc
POST /api/v1/auth/register
{
  "name": "Rajan",              // the account holder
  "student_name": "Anjali",     // required: the first student
  "phone": "9847012345",        // or email
  "password": "…", "password_confirmation": "…",
  "grade_id": 4,
  "school_id": 12,              // optional
  "medium_preference": "ml"     // optional, defaults to ml
}
```

`student_name` is required. It used to fall back to the account holder's name,
which on a parent's sign-up put the parent's name on the leaderboards in place of
the child's.
