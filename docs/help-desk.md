# Help desk

A student reports a doubt, a mistake in a question or a technical problem, and the
conversation with an administrator carries on in one thread - text and screenshots
both ways - until it is resolved. It is a chat, not a contact form.

## Data

- `support_tickets` - one conversation. Belongs to a **student** (the child who saw
  the problem) and records the **account** (`user_id`), because the reply notification
  lands in the account's inbox.
  - `category`: `question_error`, `doubt`, `technical`, `other` (`SupportCategory`).
  - `status`: `new` → `in_progress` → `resolved` / `closed` (`SupportTicketStatus`).
  - `question_id` (optional) - the question the child was looking at. Its
    `subject_id` and pinned `level_id` are copied **from the question**, never from the
    request. `grade_id` and `student_level` are the child's class and level **at
    the moment of reporting**, so they stay true after the child moves up.
  - `unread_by_student` / `unread_by_admin` - who has something they have not opened.
- `support_messages` - one message: `sender` (`student` / `admin`), optional `body`,
  and screenshots in the media-library collection `attachments`.

## Screenshots are private

A child's screen can show their name, school or anything else, so attachments live on
private storage - the `local` disk, or a private bucket chosen under Settings
([uploads-and-storage.md](uploads-and-storage.md)) - and are reachable only through signed links that expire
after `quiz.support.attachment_url_minutes` (`SupportMessage::attachmentUrls()`,
served by `SupportAttachmentController`). An `<img>` cannot send a bearer token; the
signature is the permission. JPEG, PNG and WebP only, `quiz.support.max_attachments`
per message, `quiz.support.max_attachment_kb` each.

## Rules

- A message is text, screenshots, or both - never neither.
- The first administrator reply moves a `new` ticket to `in_progress`.
- A student writing on a `resolved` ticket reopens it (`in_progress`). A `closed` ticket
  refuses student messages with `409 SUPPORT_TICKET_CLOSED`; the app offers a new
  conversation instead (`can_reply` is false).
- An administrator's reply, and moving a ticket to resolved or closed, notifies the
  account (`SupportTicketUpdated`, types `support_replied` / `support_resolved` /
  `support_closed`, with `support_ticket_id` for deep-linking). Pushes are not sent
  yet - the inbox fills, like every other notification.
- Not a plan feature: a lapsed family can still report a wrong question.
- Every student lookup is scoped to the student on the token, so a sibling's ticket id
  is simply not found.

## Student API

| | |
|---|---|
| `GET  /api/v1/support/tickets` | the child's conversations, newest activity first (paginated) |
| `GET  /api/v1/support/unread-count` | how many have an unread reply - the dot on the button |
| `POST /api/v1/support/tickets` | open one: `category`, `message`, `attachments[]`, optional `question_id` / `subject_id` (multipart) |
| `GET  /api/v1/support/tickets/{id}` | the thread with every message; marks replies read |
| `POST /api/v1/support/tickets/{id}/messages` | write in the thread: `message`, `attachments[]` |

Writes share the `support` rate limit (10 a minute per student).

## Admin panel

**Students → Help desk** (open to every panel role - most reports are about questions,
which content editors fix). The sidebar shows how many open tickets are unread.

- The list defaults to open tickets (new + in progress), unread first, filterable by
  status, category, question id and student name.
- Every row about a question shows how many reports that question has in total, and a
  box at the top lists open questions reported by more than one student - ten children
  flagging one wrong answer key reads as one problem.
- A ticket shows the conversation with screenshots, the student (name, class and
  level when reported, school, account contact), the question (id, subject, pinned
  level, text, link to edit it) and the other reports on the same question. Reply with
  text and images; change the status from the side panel.
