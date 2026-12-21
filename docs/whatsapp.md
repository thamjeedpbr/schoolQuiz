# WhatsApp

Provider-agnostic WhatsApp sending. Call sites talk to one facade; which provider
actually sends is a single env value, so moving from our own service to Meta /
MSG91 / Infobip later needs no code changes.

```
WHATSAPP_DRIVER=adam        # adam | quikpair | meta | msg91 | infobip | log
WHATSAPP_ENABLED=false      # false => everything goes to the log, nothing leaves
```

Today it carries exactly one message: the **password-reset code for accounts that
registered with a phone number and no email address**. That was previously listed
under "not built yet" in CLAUDE.md, with those accounts reset by hand.

Inbound messages ("verify with WhatsApp") are covered in [`phone-verification.md`](phone-verification.md).

**QuikPair** is connected from the panel (System → WhatsApp → Connect with
QuikPair), not from `.env`, and while connected it is the sender whatever
`WHATSAPP_DRIVER` says. Driver: `Drivers/QuikpairWhatsappService.php`; setup
calls: `Services/Quikpair/QuikpairClient.php`. Details in
[`phone-verification.md`](phone-verification.md).

## Layout

| File | Role |
|---|---|
| `config/whatsapp.php` | Driver selection, master switch, per-provider credentials |
| `app/Facades/WhatsApp.php` | The facade every call site uses |
| `app/Services/WhatsApp/WhatsAppManager.php` | Laravel `Manager` — resolves the driver named in config |
| `app/Services/WhatsApp/Contracts/WhatsAppDriverContract.php` | What every provider must implement |
| `app/Services/WhatsApp/Feature.php` | Capability keys for `supports()` |
| `app/Services/WhatsApp/Drivers/` | `AdamWhatsappService` (default) + Meta / MSG91 / Infobip / Log |
| `app/Services/WhatsApp/Messages/` | Plain-text message bodies (the WhatsApp counterpart to `app/Notifications`) |
| `app/Jobs/SendWhatsAppMessage.php` | Queued send with provider-aware back-off |

## Sending

```php
use App\Facades\WhatsApp;
use App\Services\WhatsApp\Feature;

WhatsApp::sendText($phone, 'Your code is 123456');       // inline
WhatsApp::queueText($phone, 'Anything not time-critical'); // queued
```

**Inline vs queued matters more here than in most apps.** This app has no
long-running worker — the queue uses the `database` driver and is drained by
`queue:work` runs. A queued message therefore arrives whenever that next runs,
which is no good for a code somebody is waiting on. Password-reset codes are sent
inline for that reason. Anything not time-critical should still be queued:
providers cap sends per number (Adam: 20 msg/min) and bursting risks the number.

Phone numbers are stored as bare national digits (`9847011111`). The drivers
prefix `whatsapp.default_country_code` when a number is not already
international, so call sites pass the stored value unchanged.

## Capabilities differ between providers

Branch on `supports()`, never on the driver name:

```php
if (WhatsApp::supports(Feature::TEMPLATE)) {
    WhatsApp::queueTemplate($phone, 'reset_code', [$code]);
} else {
    WhatsApp::queueText($phone, AuthMessages::passwordResetOtp($code));
}
```

| | adam | meta | msg91 | infobip |
|---|---|---|---|---|
| Text / media / location | ✅ | ✅ | ✅ | ✅ |
| Templates | ❌ | ✅ | ✅ | ✅ |
| Buttons / lists | ⚠️ text menu | ✅ | ❌ | ✅ |
| 24-hour session window applies | ❌ | ✅ | ✅ | ✅ |

Two things to internalise before switching provider:

- **`adam` has no templates.** `sendTemplate()` throws `UnsupportedFeatureException`.
- **The Cloud API drivers have the 24-hour window.** A business-initiated message
  to someone who has not written to you in 24 hours *must* be an approved
  template. A password-reset code is exactly that case, so flipping
  `WHATSAPP_DRIVER=meta` without registering an approved template first will
  silently stop resets working for phone-only accounts.

## The password-reset flow

`POST /api/v1/auth/forgot-password` takes one `login` field — email address or
phone number — and the channel follows **what the caller typed**:

- typed an **email address** → emailed **reset link**, via `password_reset_tokens`
- typed a **phone number** → **WhatsApp OTP**, via `password_reset_otps`

Deliberately not "whatever the account holds". Nearly every account here carries
both an address and a number, so choosing on the account's behalf made the
WhatsApp path unreachable in practice — it went unnoticed until a live test
produced an email every single time. A parent who deliberately asks for WhatsApp
gets WhatsApp, even if we also have an address they no longer read.

The emailed link points at the Nuxt reset screen (`FRONTEND_URL` +
`/auth/reset-password`) with `login` and `code` prefilled. It deliberately does
**not** use Laravel's stock broker token: the Flutter app posts `email` + `code`
and ships on its own release cycle, so the code must stay typeable by hand. The
link is the convenience; the six-digit code is still the mechanism, and the email
prints it as a fallback.

`FRONTEND_URL` must be set in production or every reset email links to
localhost.

`POST /api/v1/auth/reset-password` reads the same `login` field back and checks
whichever store issued the code. (`email` is still accepted there, because the
Flutter app ships separately and cannot be updated in step with this repo.)

### What the endpoint says back

It answers with a `delivery` value:

| | meaning |
|---|---|
| `sent` | a code is on its way — also returned for a suspended account and for a send that failed, so it is not proof of delivery |
| `not_registered` | no account uses that address or number |
| `not_on_whatsapp` | the account exists, but its number is not reachable on WhatsApp |

Malformed input is rejected outright (422) before any of that: `984701` is not a
number anyone could own.

**`not_registered` is a deliberate product decision, not an oversight.** It makes
an unauthenticated endpoint able to answer "is this family registered?" one guess
at a time, and on this product that list is *which Kerala families have children
using SchoolQuiz*. What keeps it bounded is the **`auth` rate limiter on the
route** — if that limiter is ever loosened or removed, this is the thing it was
holding back. The alternative (one blind message for every outcome) is a
one-line change in `AuthController::forgotPassword` if the trade ever stops
being worth it.

Registration is checked **before** WhatsApp reachability, so a parent gets the
problem they can act on, and junk numbers never cost a provider call. That order
was the other way round while the endpoint was blind, for a reason worth
remembering if you ever go back: checking reachability only for registered
numbers makes `not_on_whatsapp` quietly mean "and also not a customer".

Still *not* surfaced: the resend cooldown and daily cap. Those fire only for
numbers that already have an account, so "please wait 60 seconds" would leak
registration through a side door that `not_registered` at least does openly.

Two properties the tests pin down, both easy to break:

1. **A suspended account is never reported as unregistered.** It gets `sent` and
   no code — saying "not registered" would be a lie to somebody who has one.
2. **Codes are hashed at rest** and burn after
   `quiz.password_reset.max_attempts` wrong guesses. A 6-digit code is 10⁶
   combinations — the attempt counter is the only thing making that safe.
3. **Sends are capped per number**: one per
   `quiz.password_reset.resend_cooldown_seconds`, and
   `quiz.password_reset.max_per_day` a day. The endpoint is unauthenticated and
   sends on our own number; uncapped, a script could get that number flagged for
   spam and take every other message down with it.

## Local development

`WHATSAPP_ENABLED=false` degrades to the `log` driver: every send is written to
the log and nothing leaves the machine. Code paths stay identical, so leave it
off locally and in CI. The `.env.example` default is already `false`.

## Tests

```bash
php artisan test tests/Feature/PasswordResetWhatsAppTest.php
```

Covers channel selection, the number formats a parent might type, hashing, the
cooldown and daily cap, replay, wrong/expired codes, attempt burn-out, and
sign-out of every other device.
