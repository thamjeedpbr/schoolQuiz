# Push notifications

Pushes go through **Firebase Cloud Messaging (HTTP v1)**, which reaches Android
phones and browsers alike. iOS devices register (`POST /devices`) but are skipped
until the iOS app ships — then add `'ios'` to `config('quiz.push.platforms')` and
upload an APNs key to Firebase; nothing else changes.

## Turning it on

System → **Push notifications** → **Connection** (administrators only): upload or paste the
Firebase service-account key (Firebase console → Project settings → Service
accounts → *Generate new private key*). It is stored encrypted in `settings`
(`fcm_service_account`) and checked against Google on save. `FCM_CREDENTIALS`
(a path to the file, or the JSON itself) is the fallback for a server that keeps it
in the environment. **There is no other switch**: connected means pushes go out;
disconnecting stops every push, and the in-app inbox carries on regardless.

Sending is queued (`SendPushNotification`, `DeliverPushBroadcast`), so it needs
`php artisan queue:work`, like AI generation. Schedules and the reminder also need the
scheduler's cron entry (README).

## The screen

System → Push notifications has six tabs, each with its own address (`?tab=`), which a
save or a mistake in a form comes back to:

| Tab | Holds |
|---|---|
| Send now | write an announcement and send it at once |
| Scheduled | what is waiting (Send now / Edit / Cancel), and the same form with a time |
| Daily quiz reminder | on/off, time, wording |
| Templates | saved messages: Use, Schedule, Edit, switch off |
| Sent | what went out, was cancelled or was skipped, and how many it reached |
| Connection | Firebase |

Sending, scheduling, cancelling and templates are Actions (`ComposePushBroadcast`,
`SendScheduledPushNow`, `CancelPushBroadcast`, `SavePushTemplate`) that the panel and the
AI connector's tools both call.

## What is pushed

- **Every `StudentNotification`** — badge earned, level up, help-desk reply /
  resolved / closed. `via()` adds `FcmChannel` after `database` when
  `PushCredentials::ready()`, so the push carries the inbox row's id.
- **Announcements** an administrator composes on the same screen, to every family,
  narrowed by class, medium and plan, or to one account (by email or phone) — use that
  to test on your own phone first. Each lands in the inbox (`type: announcement`,
  bulk-inserted) and on the audience's devices; `push_broadcasts` records who sent
  what to whom and how many devices took it.

- **The daily quiz reminder** and **scheduled announcements** - both below.

## Where a tap goes

Every notification carries a `destination`: a key from `Enums\PushDestination`, with a
`destination_id` for the two that need one (`question_group`, `help_desk`). **Never a
URL.** Each app turns the key into a screen of its own, so the keys are a contract:
add a case freely, never rename a released one. A key an app does not know, and an app
from before destinations, opens the inbox.

| Notification | Opens |
|---|---|
| Badge earned / level up / help-desk reply | badges / journey map / that conversation (the website has no help desk: its inbox) |
| Daily quiz reminder | the daily quiz |
| Announcement | what the administrator picks; the inbox unless they pick something |

- **Which child.** A device belongs to the account and a quiz to a child, so the message
  also names the children it is about (`student_ids`). A tap stays with whoever is
  answering if they are among them, or if there are none; otherwise it switches to the
  first and says "Now answering as …".
- **A question group** is offered only while it is live, and its announcement goes only
  to families with a child who could open it (`Student::scopeWhoMayOpen`). If it ends
  before the tap, its screen says so and leads to the other quizzes.
- **A screen the plan does not include** leads to the plans page, as it does everywhere.

## Who gets an announcement

A class, a medium and a plan (`Enums\PlanAudience`: paid / not paid / on trial / no
plan) narrow it to families with **one child who matches all of them**. Plans belong to a
child in their current exam category, so a family with one paid child and one unpaid
child is in both groups. A cancelled plan counts as paid until it runs out.

## Scheduling

"At a date and time" stores the announcement as `scheduled`; `push:send-due` (every
minute) sends it. It may repeat **daily, weekly or monthly**, until a last day or until
cancelled. Each time it goes out, the next one is written as a row of its own - so the
history shows every send - always counted from the first date: a monthly message for the
31st goes out on the 30th in April and on the 31st again in May.

- Send now, edit or cancel from the *Scheduled* tab. Cancelling a repeating one ends the series.
- More than `quiz.push.late_minutes` (120) late, or with its group no longer live, it is
  **skipped** with the reason beside it. A repeating one carries on next time.

### Send now

A button on each waiting one (`SendScheduledPushNow`):

- **One-time:** it goes out and is no longer waiting.
- **Repeating:** it goes out once more, as a copy (`sent_from_id`), and the schedule stays
  as it was. If its own time is within `quiz.push.repeat_guard_minutes` (5), or has just
  come, this *is* that time's send and the next one is put in line, so families do not
  get it twice in a row.
- Refused, and left waiting, while its question group is not live.

## Never twice

A push cannot be called back, so each way of sending one twice is closed:

- **"Send now" and `push:send-due` together, or two presses:** both take the row's lock
  first. The second finds it gone, or finds the copy made in the last 5 minutes.
- **The form submitted twice, or an assistant repeating its call:** the same announcement
  (words, audience, screen, time) from the same person within 5 minutes is not made again;
  they are told it already went. Requests from one person wait for each other on their
  `users` row.
- **The queue job run twice:** it claims the row in one statement.

One person may create or send `quiz.push.sends_per_minute` (10) a minute, the panel and the
AI connector counted together (`PushSendLimit`).

## Templates

`push_templates`: words in both languages, the moment each is for (`Enums\PushMoment`) and
the screen it opens. Using one fills in the form; it is never linked to what was sent, so
editing it changes nothing already scheduled. None is deleted, only switched off. A template
cannot open a question group, which would soon have ended.

- **The starter set is in the migration**, so it reaches the live server with a deploy and
  runs once: no later deploy puts back wording an administrator changed. To ship more, write
  another migration; never edit the first one.
- **Tone:** playful and warm, never shaming, scary or pushy. Everyone in the audience gets
  the same words, girls and boys, so write for both, and do not say what is true of only
  some of them ("you have not played for a week"): there is no audience for that.
- **Length:** a phone shows about 40 characters of a title. The starters keep to 45, and
  110 for the message; a test holds them to it.

## The daily quiz reminder

`push:daily-quiz-reminders` (every minute) works from the time set in the panel until
`reminder_window_minutes` (90) later. **Off until an administrator turns it on**; the time
(19:00) and the wording in both languages start from `quiz.settings` and are edited on the
same screen. `{names}` becomes the children's names.

- One push per **family** per day, naming every child who has not finished, never one per
  child. `daily_quiz_reminders` holds a row per account and day, with a unique index.
- Only families with an Android or web device, and only children who have a daily quiz
  today and may play it. A child who has finished is left out.
- It expires at midnight, and the inbox keeps only the latest one.
- Once a day's run has finished, a later time set in the panel counts from tomorrow.
- Announcements are not counted against it: administrators may send as many as they like.

## The logo

The apps draw it; nothing about it is in the payload. Browsers show `notification-icon.png`
(colour) and `notification-badge.png` (Android's status bar); the Android app has the same
pair. **Android draws the small icon in one colour, whatever we send**, and each browser
and phone maker decides where, how big, and whether the large one shows at all.

## The message

- **One language per push.** The tray shows it before the app runs, so it is sent in
  `device_tokens.locale` — the `Accept-Language` the app last registered with —
  falling back to the other language when one was left blank.
- `data` (all strings): `notification_id`, `type`, and `student_id`,
  `support_ticket_id`, `badge_id`, `broadcast_id` where they apply; `destination`, and
  `destination_id` and `student_ids` (`"3,5"`) where there are any.
- Browsers get `webpush.fcm_options.link` = `{FRONTEND_URL}/app/notifications` (only
  when https — FCM rejects anything else). Always the inbox: it is what a browser still
  running an older version of the site opens.
- **No colour, icon styling or layout**, per the brand rule in CLAUDE.md.

## Failures

`FcmClient::outcome()` sorts each response: `UNREGISTERED` / 404 /
`SENDER_ID_MISMATCH` / a malformed token → the device row is deleted (the app
re-registers on its next launch); 401, 429, 5xx → retried in a fresh job for just
those devices (`quiz.push.tries`, `retry_after_seconds`); anything else fails
without touching the device — a bad payload must not cost a family their phone.

## What is saved per device

`POST /devices` stores the make, model, system and app version (see the headers in
[`api.md`](api.md)), the IP address, the language and the sign-in it came from;
`last_push_at` is the last push FCM accepted. All of it shows on the admin student page
under **Devices & sign-ins**. Firebase can hand out a new token after an app update or a
reinstall: registering it drops the sign-in's previous one.

## What the apps must do

- **Both phone apps:** send the device headers in [`api.md`](api.md) on every request.

- **Android (Flutter):** `firebase_messaging`; send the FCM token to `POST /devices`
  with `platform: android` and `Accept-Language` on every launch and on
  `onTokenRefresh`; `DELETE /devices` on sign-out.
- **Web (Nuxt):** built - see `../schoolQuiz-Frontend/docs/push-notifications.md`. It
  needs the same Firebase project's web config and VAPID key in its environment.
