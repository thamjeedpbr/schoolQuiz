# Phone verification

One site-wide switch, **System → Settings → Phone verification**, picks how a phone
number is proven. It applies to **registration, phone login and password reset**.

| Value | Behaviour |
|---|---|
| `off` (default) | Nothing is verified. The app behaves as before. |
| `otp` | We message a 6-digit code on WhatsApp; the student types it in. |
| `whatsapp` | The student taps a button, WhatsApp opens with `VERIFY <code>` ready, they send it **to our number**, and Quikpair's webhook tells us who sent it. |

Read through `AppSettings::phoneVerificationMethod()`; tunables are in
`config/quiz.php` → `phone_verification`.

## The WhatsApp method needs a number and a webhook

`whatsapp` only works with a number to message and the webhook secret that proves
QuikPair's report (`Support\WhatsappInbound::ready()`): both come from the QuikPair
connection, else `WHATSAPP_VERIFY_NUMBER` + `QUIKPAIR_WEBHOOK_SECRET`.

- The settings screen **refuses** to switch to `whatsapp` until both exist.
- If they go away later (QuikPair disconnected), `AppSettings::phoneVerificationMethod()`
  answers **`off`** - no family is handed a `wa.me` link with no number - while
  `chosenPhoneVerificationMethod()` keeps the admin's choice. The settings screen shows
  it as *paused*, and it is live again the moment WhatsApp is connected.

## Why the WhatsApp method is safe

Two things must agree: the one-time code in the text **and** the sender number on the
inbound message. The sender is supplied by WhatsApp and cannot be forged by the student;
the code ties the message to one attempt. Forwarding somebody else's code from another
phone fails the number check. The code is random (10 chars, ~8e14), single-use, expires
in an hour (`whatsapp_expires_minutes`; a typed OTP keeps 10 minutes) and is stored as a sha256 hash — not encrypted, because there is nothing
to decrypt: we look the message's code up and compare.

## Signing up: the form is saved first

With verification on, sign-up is saved before the number is proven, so the account is
made by the family's message itself - even if the sign-up page is gone by then.

1. `POST auth/register/start` checks the whole form and keeps it in
   `pending_registrations` with a registration ID (`HW` + 8 digits). The details are
   encrypted and hold the password only as a hash.
2. The family sends us the ready-made message: `REGISTER <code>` and
   `Registration ID: HW…`. The code, the ID and the sender's number must all agree.
3. The webhook creates the account (`CompleteRegistration`), wipes the saved details, and
   replies with a **welcome by name** and an **Open app** button that signs them in.
4. The page that was waiting sees `verified` and calls `POST auth/register/finish`
   for its own session. Whichever comes first makes the account; the other finds it.

The form asks for the number first (`auth/register/check`): one already registered is
said at once, and an unfinished sign-up from the same device is filled in again, bar the
password. The website and app keep the `reference` on the device for that.

Starting again replaces the last try. `model:prune` removes rows after a day. With `otp`
the same two calls work, but no welcome is sent on WhatsApp: the family has not messaged us,
so free-form messages are not allowed. The older `auth/phone/start` + `auth/register`
pair still works, for app versions already installed.

## API

All under `/api/v1`, all in the standard envelope.

| Endpoint | Purpose |
|---|---|
| `GET auth/phone-method` | `{method}` — which screen to draw. |
| `POST auth/phone/start` `{phone, purpose: register\|login}` | Opens a verification. Returns `reference`, `method`, `expires_in`, and for `whatsapp` a `whatsapp: {number, text, url}` (`url` is a ready `wa.me` link). |
| `POST auth/phone/verify` `{reference, code}` | OTP method: checks the typed code. |
| `GET auth/phone/{reference}` | Poll: `pending` · `verified` · `used` · `expired`. |
| `POST auth/phone/login` `{reference}` | Spends a *login* proof and returns the usual token + user + student. |
| `POST auth/register/check` `{phone, reference?}` | Asked once the number is typed, before the rest of the form shows. `registered`, `new`, or `pending` with the saved `details` (never the password) - **only** for the device holding the `reference` from its own `start`; anyone else is told `new`. |
| `POST auth/register/start` | The sign-up form, saved until its number is proven. Answers like `auth/phone/start`, plus `registration_id`. |
| `POST auth/register/finish` `{reference}` | Once `verified`: the usual token + user + student. Works once. `PHONE_TAKEN` if the number got an account meanwhile. |
| `POST auth/register` + `phone_verification` | Required when a phone is given and the method is not `off`. |
| `POST auth/forgot-password` | With `whatsapp` and a phone typed, returns `method`, `reference`, `whatsapp` instead of sending a code. Email resets and the `otp` method are unchanged. |
| `POST auth/reset-password` + `verification` | Instead of `code`, spend a completed *reset* proof. |
| `POST webhooks/quikpair` | Quikpair → us. Signed; see below. |

A proof is **single-purpose** (a register proof cannot sign anyone in or reset a
password), **single-use**, bound to its number, and spendable for an hour after it
was proven. Errors: `PHONE_NOT_VERIFIED` (422), `PHONE_TAKEN`, `NOT_REGISTERED`,
`VERIFICATION_RATE_LIMITED` (429), `PHONE_VERIFICATION_DISABLED` (409).

`NOT_REGISTERED` on login is the same deliberate disclosure forgot-password makes
(see [`whatsapp.md`](whatsapp.md)); the `auth` limiter is what bounds it. A suspended
account is never reported as unregistered.

## Setting up QuikPair

**System → WhatsApp → Connect with QuikPair.** No `.env` values are needed.

1. The admin is sent to QuikPair's approval screen (`connect-app`) with our
   callback URL and a `state` held in the session, asks for `messages:send`,
   `messages:read`, `templates:read`, `templates:write`, `webhooks:manage`.
2. They sign in and choose **Allow** - and tick **Allow paid messages**, or OTP
   templates are refused (`402 paid_not_allowed`).
3. QuikPair returns to `/admin/whatsapp/callback?code=qpc_…&state=…`; the server
   checks `state` and swaps the code for a key at `POST /connect/exchange`.
4. `ConnectQuikpair` then, by itself:
   - reads `GET /account` → our number (used in the `wa.me` link) and `phone_number_id`
     (events for any other number of the company are ignored);
   - registers `POST /webhook-endpoints` for `message.received` + `template.status`
     at `QUIKPAIR_WEBHOOK_URL` or this app's `/api/v1/webhooks/quikpair`, storing
     the returned `whsec_` secret;
   - finds or creates the `schoolquiz_login_code` **AUTHENTICATION** template
     (copy-code button). Meta reviews it; `template.status` records the result.

The key and secret are encrypted in `quikpair_connections`. While a connection
exists **QuikPair is the WhatsApp sender** for everything (`WhatsAppManager`
prefers it over `WHATSAPP_DRIVER`). Disconnecting removes our webhook at QuikPair;
the key must also be revoked in QuikPair (WhatsApp → API & Webhooks) - their API
cannot revoke itself.

A step that fails (QuikPair only accepts a **public https** webhook URL, so it
always fails from `schoolquiz.test`; a plan limit; Meta refusing the template)
leaves the connection in place with the reason on screen and a **Retry setup**
button. **Send test event** asks QuikPair to deliver a signed sample.

The `.env` route still works without a connection: `QUIKPAIR_WEBHOOK_SECRET`,
`WHATSAPP_VERIFY_NUMBER`, `QUIKPAIR_PHONE_NUMBER_ID`, `WHATSAPP_OTP_TEMPLATE`.

Signature check: `X-QuikPair-Signature: t=<unix>,v1=hmac_sha256(secret, "<t>.<raw body>")`,
rejected when `t` is more than 5 minutes old. **With no secret every request is
refused.** Not IP-throttled; answers 200 to any signed message, matched or not.

## Things to know

- **OTP** is a business-initiated message, so on QuikPair (and Meta, MSG91,
  Infobip) it reaches a parent who has not messaged us only as an approved
  template. Through QuikPair the code goes in the body and behind the copy-code
  button. Until the template is approved, codes go as plain text, which only
  reaches people inside the 24-hour window. `adam` has no templates.
- The WhatsApp method needs nothing sent by us to work, so it has no template or
  24-hour-window problem, but it does need the business number to be connected in Quikpair.
- Once a code matches, we reply in the chat (`SendPhoneVerifiedReply`, after the
  webhook's 200): the welcome above, or "✅ Your number is verified!", with an **Open
  app** button. Only a matching code gets it, and a failed send is only logged. The
  button is a one-time sign-in link (`/auth/whatsapp?r=…`, or the reset page), good for
  one hour. Used or expired, it goes to the login page - or straight into the app where
  somebody is already signed in. With no account yet (older apps' sign-up) it is
  `quiz.phone_verification.open_app_url` (`APP_OPEN_URL`, default the website's
  `/app`). Opening the app when it is installed is the phone's job:
  the iOS app (Associated Domains + `/.well-known/apple-app-site-association`) and
  the Android app (`autoVerify` intent filter + `/.well-known/assetlinks.json`)
  must claim that address on the website's domain. Without that, the button opens
  the website. A sender other than QuikPair gets the address in plain text.
- Cooldown (60 s) and a daily cap (10) apply per number and purpose to both methods.
- `users.phone_verified_at` records the proof. Nothing gates on it yet.
- The Nuxt app and the Flutter app need the matching screens; nothing here changes
  `auth/login` with a password.
