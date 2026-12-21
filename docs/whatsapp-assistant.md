# WhatsApp assistant

Families can do the everyday things from WhatsApp itself: say "hi" to our number,
get a menu, and act on it - open the app already signed in, reset a password, get
a certificate, subscribe - without typing a password or a code. Later steps add
answering questions in the chat and WhatsApp Flow forms (see "Roadmap").

Switched on under **System → Settings → WhatsApp assistant** (off by default), and
only works while QuikPair is connected (System → WhatsApp): it needs QuikPair's
interactive messages and its signed webhook. Off, or not connected, the webhook
behaves exactly as before - verification codes only, no replies.

## Why a message is enough proof

Every message reaches us through QuikPair's **signed** `message.received` webhook,
and its `from` is the number WhatsApp delivered it from. A student cannot forge
that, which is the same reason "verify with WhatsApp" is safe
([`phone-verification.md`](phone-verification.md)). So the assistant treats "this
message came from 9446…" as "the holder of 9446… is asking", and that is the only
identity it acts on:

- a number with no account gets the sign-up link and nothing else;
- a link is only ever sent **to the number on the account it opens**;
- nothing that arrives in the text (a phone number, a name) is ever trusted.

## The links

A sign-in link is an ordinary `phone_verifications` row - the same proof the
website's WhatsApp log-in spends - created already verified for the sender's
number, with `usable_until` set `quiz.whatsapp_assistant.link_minutes` (2) from now:

| Menu item | Proof purpose | Opens |
|---|---|---|
| Log in | `login` | `/auth/whatsapp?r=…` → `POST auth/phone/login` → `/app` |
| Subscribe | `login` | … → `/app/subscription` |
| My certificate | `login` | … → `/app?certificate=1` |
| Reset password | `reset` | `/auth/reset-password?login=…&verification=…` (10 minutes: spent on submit) |

The URL is never shown: it travels inside a WhatsApp **link button** (`cta_url`).
It works **once**, for **two minutes**, and the website removes it from the address
bar before spending it. Opening it later gets "this link has expired - send *menu*
for a new one". Spending happens on a POST from the page, never on the GET, so a
link preview or a browser prefetch cannot use it up.

`usable_until` is new and only the assistant sets it; every other proof keeps the
`spend_within_minutes` window it always had.

## The conversation

Any text that is not a verification code, and any tap on one of our buttons:

1. **Not registered** - "This number isn't registered with Hywill yet" and a
   *Register* button to the website's sign-up.
2. **Registered** - "Hi Anu! 👋" (the student's name; the account is capped at one
   child) and a list:
   - **My certificate** - only while the child is in a top ten, certificates are
     switched on and the plan includes leaderboards. Names the best title in the
     same words as the app ("You're today's topper at GUPS Kottooli").
   - **Subscribe** - while the family is not on a paid plan (trial or lapsed).
     Lapsed families are reminded they still have their free questions a day.
   - **Log in** - open Hywill signed in.
   - **Reset password** - choose a new password, signed in afterwards.

"Get my password" is deliberately not an option: passwords are stored hashed, so
nobody - us included - can send one.

## After a payment

When a payment is applied for the first time (`ApplyPayment`), and the family's
number has messaged us in the last 24 hours, the assistant sends a plain message:
"Payment received - your plan is active until …". Plain text, not a template:
WhatsApp only allows free-form messages inside the 24-hour window that the
family's own message opened, and a family that paid from our Subscribe button is
always inside it. Outside the window nothing is sent (a template would be needed,
which is not built).

## Limits

- **Duplicates.** QuikPair retries, and the panel can resend a delivery; each
  message id is handled once (`whatsapp_chats` keeps nothing of the text).
- **Replies per number** - `replies_per_hour`, so two bots cannot loop forever.
- **Links per number** - `links_per_hour`.
- Replies are sent **after** the webhook has answered, so QuikPair never waits on
  our own sends.

## QuikPair settings that must be off

QuikPair has its own auto-replies and self-service menu. Left on, families get two
answers to every "hi". Turn them off for this number, or turn on
**WhatsApp → Settings → API only**, which switches them off and stops QuikPair
keeping message content.

## Roadmap

2. **Questions in the chat.** "Answer questions" serves the feed one question at
   a time (`ServeQuestions`, `RecordAnswer` - nothing new about grading, scoring,
   allowance or leaderboards), options as list rows, the result after each, a
   summary after five, then *Continue* or *Menu*. The five is pacing for a chat,
   not a stored quiz: there is no set row, no score of its own. State per number in
   `whatsapp_chats.state`.
3. **Flow forms.** Our own WhatsApp Flows created through QuikPair (`POST /flows`
   with a `data_url`): registration (with the school picker served live) and a
   question screen per question. Until Meta publishes a form, step 2's chat
   messages stand in.
