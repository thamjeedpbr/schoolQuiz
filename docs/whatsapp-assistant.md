# WhatsApp assistant

Families can do the everyday things from WhatsApp itself: say "hi" to our number,
get a menu, and act on it - open the app already signed in, reset a password, get
a certificate, subscribe - without typing a password or a code. A number with no
account can try five questions free and sign up with a form inside WhatsApp.

Switched on under **System → WhatsApp → WhatsApp assistant** (or System →
Settings; one setting, off by default), and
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
number, with `usable_until` set `quiz.whatsapp_assistant.link_minutes` (60) from now:

| Menu item | Proof purpose | Opens |
|---|---|---|
| Log in | `login` | `/auth/whatsapp?r=…` → `POST auth/phone/login` → `/app` |
| Subscribe | `login` | … → `/app/subscription` |
| Reset password | `reset` | `/auth/reset-password?login=…&verification=…` (`reset_link_minutes`, also 60: spent on submit) |

The URL is never shown: it travels inside a WhatsApp **link button** (`cta_url`).
It works **once**, for **one hour**, and the website removes it from the address
bar before spending it. Opening it later goes to
the login page, which says why. Spending happens on a POST from the page, never on the GET, so a
link preview or a browser prefetch cannot use it up.

`usable_until` is new and only the assistant sets it; every other proof keeps the
`spend_within_minutes` window it always had.

## The conversation

**Every message gets an answer.** Text that is not a verification code, a tap on
one of our buttons, and any other kind of message - a photo, voice note, video,
sticker, document, location or contact - is answered: with the menu for a
registered family, *Try 5 questions* / *Register* for a number with no account.
Only an emoji reaction (not a message) and a completed WhatsApp form (its own
endpoint has already answered) get nothing, and `replies_per_hour` (30) per
number stops two bots answering each other forever.

**No dead ends.** Every message the assistant sends carries something to tap: a
link always sits behind a button, never in the text, and a message that would
otherwise end the conversation ("no certificate yet", "you're subscribed",
"payment received", "too many links", "this number already has an account")
**is the menu** - a list whose *☰ Menu* button opens the options at once (Daily
Quiz, Answer questions, My certificate, Subscribe, Open Hywill, Reset password), with that
message as its text. Never a Menu button that only sends the menu. Sign-up in the chat puts **✖ Cancel** under every question that wants a
typed answer, and a cancelled sign-up offers *Try 5 questions* and *Register*. The
certificate comes as the picture with the words and buttons under it (a button
message with an image header). Inside a WhatsApp form there is no button to give,
so opening a form that has expired or been used sends the chat the menu - or *Try
5 questions* / *Register* for a number with no account - once per form
(`WhatsappAssistant::formClosed()`). The only message without one is the reply to
a blocked account, which nothing here can help.

Any text that is not a verification code, and any tap on one of our buttons:

1. **Not registered** - "This number isn't registered with Hywill yet" and a
   *Register* button to the website's sign-up.
2. **Registered** - "Hi Anu! 👋" (the student's name; the account is capped at one
   child) and a list:
   - **My certificate** - only while the child is in a top ten, certificates are
     switched on and the plan includes leaderboards. Sends the top certificate -
     the first title of the same list the app's home screen shows - as a picture
     captioned "You're today's topper at GUPS Kottooli", then a message of its own
     with *Answer questions* and *Menu*, so the chat goes on even if the picture
     does not arrive. The picture is drawn on the server by `CertificateImage`
     (the website's design, in the app's Baloo 2 and Manrope, OFL) and
     **uploaded** to WhatsApp through QuikPair (`POST /media`, the key's
     `media:write`), so nothing has to fetch it from our server - hosting can
     block Meta's fetcher. A key from before `media:write` was asked for falls
     back to a link, `GET /whatsapp/certificate/{student}`, signed for 15 minutes
     over the path only (`signed:relative`, always sent as https: behind a proxy
     PHP may see the request as http); the admin's WhatsApp page asks for
     **Reconnect** until the key can upload.
   - **Subscribe** - while the family is not on a paid plan (trial or lapsed).
     Lapsed families are reminded they still have the Daily Quiz.
   - **Log in** - open Hywill signed in.
   - **Reset password** - choose a new password, signed in afterwards.

"Get my password" is deliberately not an option: passwords are stored hashed, so
nobody - us included - can send one.

## Form or chat

Questions and sign-up each work two ways, chosen under System → WhatsApp → *Form
or chat* (`AppSettings::whatsappPrefersForm()`, `form` by default):

- **Form** - a WhatsApp Flow, a screen at a time inside WhatsApp.
- **Chat** - the same steps as messages with buttons and lists.

A form is used only once Meta has published it. Until then, or if Meta ever blocks
it, the chat does the same job, so choosing "form" never leaves a family stuck.
Both forms are created at Meta when QuikPair is connected (`SetUpWhatsappForms`,
called from `ConnectQuikpair`); each failure is recorded against its own form and
shown on the page with a button to set it up again. **Refresh** re-reads their
review status (`GET /flows`). One signing secret serves both forms' endpoints,
`POST /whatsapp/flows/{register|quiz}` - outside `api/v1`, because they answer in
Meta's `{screen, data}`, not our envelope. `QUIKPAIR_FLOW_BASE_URL` sets the public
https address when `APP_URL` is not one.

## Questions for a registered child

"Answer questions" in the menu serves a set of `set_size` (5) questions from the
child's **own feed**: `ServeQuestions` serves and `RecordAnswer` records, exactly
as in the app (`QuizQuestions`). The same pool, retirement, decaying points,
lapsed allowance, streaks and leaderboards - a set is pacing for a chat, not a
stored quiz, and nothing about it is kept beyond where the child is in it. Only
questions WhatsApp can show are served (`QuizQuestions::showable()`: multiple
choice or true/false, no picture, two to ten options).

- In the chat: the question with its options, a list to tap, right or wrong with
  the points, then the next; a summary after the set with *Next 5* and *Menu*.
- In the form: the **whole set loads when the form opens** - every question and its
  options in the first response - so moving between questions (`QUESTION_ONE`…,
  Meta allows letters and underscores only in screen ids) happens on the phone with
  no wait. The answers go back together from the last question and are recorded
  then, one by one, through `RecordAnswer`. The answer key never goes to the phone,
  so right and wrong show on the `SUMMARY` screen for the whole set: for each
  question its number and result ("Question 3 - ❌ Wrong", "✅ Correct +10"), the
  question, *Your answer*, and *Correct answer* - or "That is the correct answer".
  An option longer than a line goes on its own line under its label. The same
  review is sent to the chat, before the score and its buttons, so it stays there. A set can be
  shorter than the form (free questions nearly used, the bank nearly empty): each
  question screen knows whether it is the last (`e<n>`) and says Finish, not Next.
  When a set ends, a paid child's chat gets the summary **with the next set's form**
  straight away, ready while the summary is read.
- **📅 Daily Quiz** (`daily`) is in every child's menu, paid or not: today's set
  (the ones WhatsApp can show - the rest are pointed to the app), answered through
  `RecordDailyQuizAnswer`, once each. It is the app's own set and record, so a quiz
  started in one carries on in the other; when only questions WhatsApp cannot show
  are left, the button is *Finish in the app*, straight to them. When it is done, and whenever it is asked
  for again that day, the reply says how long until the next one opens
  (`AssistantMessages::dailyDone()`).
- **Not paid** (a trial, or no plan): the Daily Quiz is **all** they play here -
  no *Answer questions* row, and an old one still in the chat opens the Daily
  Quiz. When it is done the reply has **one button, ⭐ Subscribe**, which signs
  the family in on the subscription page (`/app/subscription`, a sign-in link
  within `links_per_hour`). See `QuizQuestions::dailyOnly()`. Setting
  `free_questions_per_day` above 0 gives them that many feed questions a day
  as well (a child with no plan also needs `lapsed_daily_limit` above 0).
- **Paid**: *Answer questions* too, not counted.
- A tap on an old question, or a second tap, counts for nothing.

## A number with no account

"hi" from a number with no account gets two buttons: **Try 5 questions** and
**Register**. The demo and sign-up each run as a form or in the chat (above).

### A sign-up left unfinished

- **Saved on the website or app** (`pending_registrations`): "hi" or *Register* shows
  the parent's and student's names and class, with **Create account** and **Start
  again**. The message proves the number, so no code is needed. The password typed on
  the website is **not** used - whoever typed it only claimed this number - and the
  school is not shown, in case the number was a typing mistake.
- **Half-way in the chat**: **Carry on** asks the question it stopped at.
- **Half-way in the form**: a new form opened within a day keeps the names.

A number that already has an account never sees sign-up: it gets the menu.

### After signing up

Wherever it was done, two messages: a welcome with **Open app** (signed in, once, for
one hour), then the menu, to carry on in the chat instead.

### The free demo

*Try 5 questions* starts at once - no class or medium to choose: five random
questions from the whole bank, any class and either medium, one at a time, as chat
messages - the question and its options in the
text, the options again as list rows to tap. Right or wrong after each (with the
explanation when both explanation switches allow it), a score after five, then
*Register* - and *Try again* only if `demos_per_day` allows another today.

- Only published and verified questions that are general (not group-only), not
  premium, not pinned to a level, multiple choice or true/false, with no picture;
  never two from one translation pair.
- **Nothing is recorded.** There is no student to record it against, so no
  `question_responses`, no points, no leaderboard. The demo's state - which five,
  which one is out, how many right - is `whatsapp_chats.state`, and the answer key
  never leaves the server: a tap carries the option id, and the server grades it.
- A tap on an old question's row is ignored, so tapping twice cannot score twice.
- `demos_per_day` (**1**) per number on India's day: five questions, then only
  *Register* - "hi" the same day no longer offers *Try 5 questions*. It also stops
  the demo being used to read the bank out.
- As a form: the questions form, all five loaded when it opens - graded the same
  way, recorded nowhere.

### Sign-up in the chat

The form's fields as messages: parent's name and child's name typed, girl/boy as
buttons, date of birth typed (14-06-2016) or skipped, class as a list, district and sub-district as lists a page at a
time ("More…"), and the school found by typing part of its name (or "Not listed"
and its full name). Every answer is checked with the same `RegisterRequest` rules
as it is given (`RegistrationForm::check()`), and the account is made by the same
`RegistrationForm::createAccount()`. "cancel" stops it.

**Which exam** is asked only when more than one is open for sign-up (active and
published, `RegistrationForm::signUpCategories()`): after the date of birth, as buttons
for up to three and a list beyond. The class list then holds that exam's classes only,
and an exam without classes (PSC) skips the class and goes straight to the district.
A chosen exam is kept whatever the class does later, as on the website. With one exam
open nothing is asked: the class decides it, unless that exam has no classes, when it
is filled in.

**No password is asked - in the chat or the form.** The family signs in with
WhatsApp: the menu's *Log in*, or *Log in with WhatsApp* on the website and app.
The account gets a random password nobody knows (`createAccount()`), and the
welcome says so, with an *Open app* button, before the menu. A
family that wants a password sets one later with the menu's *Reset password*.

### The registration form (WhatsApp Flow)

The same fields as the website's sign-up, in three screens: about the child
(parent's name, child's name, girl/boy, date of birth with a date picker - optional,
no older than 25 - and class) → school, whose *Create account* makes the account. As on the website, the classes
are those of the exams open for sign-up and no medium is asked: every sign-up
is Malayalam medium.

With more than one exam open, an *Exam* dropdown heads the first screen. Choosing one
asks the server for its classes at once (`trigger: category`, as the district list
does), keeping the names typed so far; the class dropdown is hidden for an exam without
classes. The check behind *Next* asks for the exam, and for a class of it when it has
classes. With one exam open both dropdowns behave as before and the exam is hidden.

**The form's layout is versioned** (`RegistrationForm::VERSION`, stored as
`quikpair_connections.register_flow_version` when the panel sets the form up). Meta
keeps its own copy of the form and refuses an answer that does not fit it, so a form
set up before the exam dropdown (version null) keeps getting answers in its first
shape - and while it is the one at Meta, a sign-up that needs the exam question runs in
the chat instead. Setting the form up again from System → WhatsApp brings the new
layout. Raise `VERSION` with any change to the form's screens or data.

The school screen holds district, sub-district and school together. Choosing a
district asks the server for its sub-districts at once (the dropdown's
`on-select-action`, `trigger: district`), and choosing a sub-district for its
schools - no Next in between; a list not reachable yet is hidden. Lists are filled
live from our tables; every sub-district has well under the 200 entries a dropdown
can hold.

- **The number is the one we sent the form to.** QuikPair forwards each screen to
  `POST /whatsapp/flows/register` (outside `api/v1`: it answers in Meta's
  `{screen, data}`, not our envelope) signed with the form's own secret. A form we
  send carries our own one-time `flow_token`; its row in `whatsapp_flow_sessions`
  holds the number, the answers so far, and an expiry. Nothing in the form's data
  can change the number.
- **Same rules as the website.** Each screen is checked against `RegisterRequest`'s
  own rules for its fields, and the last one against all of them; the account is
  made by `RegisterStudent`, trial included. The number counts as verified -
  WhatsApp proved it.
- Errors show on the screen they belong to. The number already having an account by
  the time the form is sent back is refused on the last screen.
- On success the form closes and the chat says welcome, with the menu.
- The form is created when QuikPair is connected (or from System → WhatsApp): our
  Flow JSON goes to QuikPair (`POST /flows`), which creates it at Meta. Until Meta
  publishes it, *Register* signs up in the chat instead.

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

- Pictures in questions (a form's `Image` component, or a media message in the
  chat) - such questions are left out today.
- A template for "Payment received" outside the 24-hour window.

## Links go to the live website

Every button opens `quiz.whatsapp_assistant.site_url`, which is `FRONTEND_URL` -
and, with none set, `https://hywill.in` (password-reset links too). Local
development sets `FRONTEND_URL` to its own address. The admin's WhatsApp page shows
where the buttons go, and warns in red when it is not an https address families
can reach.

After a change to either form's definition, press **Set the form up again** on the
admin's WhatsApp page so Meta gets the new one.
