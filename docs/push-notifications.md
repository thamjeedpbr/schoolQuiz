# Push notifications

Pushes go through **Firebase Cloud Messaging (HTTP v1)**, which reaches Android
phones and browsers alike. iOS devices register (`POST /devices`) but are skipped
until the iOS app ships — then add `'ios'` to `config('quiz.push.platforms')` and
upload an APNs key to Firebase; nothing else changes.

## Turning it on

System → **Push notifications** (administrators only): upload or paste the
Firebase service-account key (Firebase console → Project settings → Service
accounts → *Generate new private key*). It is stored encrypted in `settings`
(`fcm_service_account`) and checked against Google on save. `FCM_CREDENTIALS`
(a path to the file, or the JSON itself) is the fallback for a server that keeps it
in the environment. **There is no other switch**: connected means pushes go out;
disconnecting stops every push, and the in-app inbox carries on regardless.

Sending is queued (`SendPushNotification`, `DeliverPushBroadcast`), so it needs
`php artisan queue:work`, like AI generation.

## What is pushed

- **Every `StudentNotification`** — badge earned, level up, help-desk reply /
  resolved / closed. `via()` adds `FcmChannel` after `database` when
  `PushCredentials::ready()`, so the push carries the inbox row's id.
- **Announcements** an administrator composes on the same screen, to every family,
  narrowed by class and/or medium, or to one account (by email or phone) — use that
  to test on your own phone first. Each lands in the inbox (`type: announcement`,
  bulk-inserted) and on the audience's devices; `push_broadcasts` records who sent
  what to whom and how many devices took it.

## The message

- **One language per push.** The tray shows it before the app runs, so it is sent in
  `device_tokens.locale` — the `Accept-Language` the app last registered with —
  falling back to the other language when one was left blank.
- `data` (all strings): `notification_id`, `type`, and `student_id`,
  `support_ticket_id`, `badge_id`, `broadcast_id` where they apply.
- Browsers get `webpush.fcm_options.link` = `{FRONTEND_URL}/notifications` (only
  when https — FCM rejects anything else).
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
- **Web (Nuxt):** the Firebase JS SDK with the project's web config and VAPID key, a
  `firebase-messaging-sw.js` service worker, ask permission from a user gesture, then
  `POST /devices` with `platform: web`.
