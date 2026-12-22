# Subscriptions — design

**Status: per-student, per-category plans built (December 2026, first section). S1 built, plus the admin screens, the family's own plan page, and paying online through Razorpay (S2, see "Paying online" below). Automatic renewal, cancelling, refunds and an admin payments ledger are not built.** Written before any code so the schema and
the rules could be argued with cheaply; the decisions taken are recorded at the foot.

## Per student, per exam category — built December 2026

**This replaces "one subscription per account" below.** Where the older sections say
*account* or talk about slots and extra children, read this section instead.

Families asked for an LSS child and a USS child on one login, each on the plan (and
price) for their own exam. So:

| | |
|---|---|
| Who holds access | the **student** — `subscriptions.student_id`. `user_id` is the account that pays. |
| Per category | `subscriptions.exam_category_id`. A student has one row per category they have been in; the one that counts is the row for the category they are in **now** (`Student::currentSubscription()`). |
| Plans | `plans.exam_category_id`, null = sold to every category. A category's own plans **replace** the general ones on its price list (`Plan::scopeOfferedTo`); a category with none is offered the general plans. FREE is always listed. |
| Trial | 7 days, **once per student per category** (`StartTrial::forStudent`): at registration, on `POST /students`, and when a class change moves a child into a category they have no row for (`StudentObserver::updated`, `ResyncExamCategories`). Moving back keeps the old row, paid or lapsed. A category may have its own default (trial) plan; otherwise the general one. |
| Children per account | `quiz.subscription.max_students` (5) — a plain cap. Each plan covers one student; extra child slots are retired. |
| Lapsed allowance | counted per student, not per family. |

### API

```
GET  /plans?exam_category_id=   public; that category's plans. Signed in as a child,
                                their category is used when none is given. Each plan
                                carries `exam_category` (null = every category).
GET  /subscription              the token's child; from an account token, `student_id`
                                or the default child. Carries `student` and `exam_category`.
GET  /subscriptions             every child on the account with their own subscription
POST /subscription/checkout     { plan_price_id, student_id? } - buys for one child
```

Checkout resolves the child with `CurrentStudent::forAccountRequest`: a child's own
token buys for that child (naming a sibling is a 403), an account token names an owned
`student_id` (anyone else's is a 404), else the default child. A plan for another
category is refused with `PLAN_NOT_FOR_CATEGORY` (422). The payment records
`student_id` and `exam_category_id`, so the webhook applies it to that child and
category even if it lands after a class change.

### WhatsApp

A chat plays as one child (`whatsapp_chats.student_id`; the default child until
changed). With two or more children the menu has **🔄 Switch child**, which lists each
child with their category and plan ("LSS · Free trial until 29 December 2026"); tapping
one (`switch:{id}`, checked against the account) switches the chat. Free questions,
the daily-quiz fallback, the certificate and Subscribe are that child's; Subscribe opens
`/app/subscription?student={id}`.

### Admin

Plans have an **Exam category** field; "New students start here" is per category.
Subscriptions are listed by account with each child's plan, and granted per child
(`student_id` on the form); a plan for another category is refused.

### Migration

`2026_12_22_100000_subscriptions_per_student` copies each account's subscription onto
every child it has, in that child's current category, so nobody loses access they had.
The original row (and its payments) goes to the default child.

### Not built

HSS (classes 11–12) and PSC (adult candidates with no class) need classes, and a
registration path, that do not exist yet; once they do they are new `exam_categories`
rows and get plans like any other.

## What we are selling

*Superseded by the section above: subscriptions are now per student, per category.*

One subscription per **account**, not per child. A family buys access once and their
children study under it — which is the only shape that makes sense given that an
account already holds one or more students.

> **Now one student per account.** `quiz.subscription.max_students` (= 1) caps every
> plan at one student and switches extra slots off whatever the setting says. The slot
> design below is what applies again if that is set to `null`.

Every plan includes **two student slots**. A family with a third child buys extra slots
on the same billing cycle - **only while "Let families add extra children" is on under
System → Settings** (`AppSettings::extraStudentsEnabled()`, default off). Off, a family
has exactly the plan's children: `GET /plans` returns `extra_students_available: false`
and null extra-child prices, checkout refuses `extra_students > 0` with
`EXTRA_STUDENTS_UNAVAILABLE` (422), and the extra-child fields are hidden on the price
and subscription screens. Slots a subscription already holds are still honoured.

Every new registration starts a **7-day free trial** with no payment details, so a
parent can watch their child use it for a week before deciding.

| | |
|---|---|
| Billing cycles | monthly · 6-monthly · yearly |
| Included students | 2 |
| Extra student | bought in units of 1, billed on the same cycle |
| Trial | 7 days, automatic, no card |

---

## The shape

Four tables. Prices are **rows, not code** — the same rule that governs exam
categories. Changing a price, adding a plan or running a Onam discount must not need a
deploy.

### `plans` — what can be bought

| Column | Type | Notes |
|---|---|---|
| `code` | varchar(30) unique | `TRIAL`, `FAMILY`, … |
| `name` | **json¹** | `{"ml": "...", "en": "..."}` |
| `description` | **json¹** | nullable — the bullet list on the pricing card |
| `included_students` | unsigned tinyint | default 2 |
| `trial_days` | unsigned smallint | 0 for paid plans, 7 for the trial |
| `includes_premium` | boolean | may serve `questions.is_premium` rows |
| `is_default` | boolean | the plan a new account lands on |
| `order`, `is_active` | | |

### `plan_prices` — the same plan at three cadences

| Column | Type | Notes |
|---|---|---|
| `plan_id` | FK → plans | cascade |
| `period` | enum | `monthly, half_yearly, yearly` |
| `amount` | unsigned int | **in paise**, never a float — what is actually charged |
| `base_amount` | unsigned int | **nullable** — the struck-through "was" price |
| `extra_student_amount` | unsigned int | paise, per extra child, same cycle |
| `base_extra_student_amount` | unsigned int | nullable, the "was" for an extra child |
| `currency` | char(3) | `INR` |
| `is_active` | boolean | |

Unique `(plan_id, period)`. The trial plan has no prices.

A yearly price is a **separate row**, not a monthly price × 12. Discounting the longer
cycle is the whole reason to offer it, and that discount is a number somebody decides,
not a formula.

**`amount` stays what is charged.** Every payment, renewal and total already reads it,
so it keeps its meaning; `base_amount` is only the figure shown crossed out beside it.
Null means no offer — a different thing from a base equal to the price, and it reads
differently in every query.

A base at or **below** the charged amount is rejected by the admin form. A discount
that is not one is a lie told in the shop window, and `hasDiscount()` refuses to call
it one even if a row somehow gets written that way. The percent is computed on the
server and sent to the client, so two surfaces cannot round it differently.

### `subscriptions` — one per account

| Column | Type | Notes |
|---|---|---|
| `user_id` | FK → users | the account |
| `plan_id` | FK → plans | |
| `plan_price_id` | FK → plan_prices | nullable — the trial bought nothing |
| `status` | enum | `trialing, active, past_due, cancelled, expired` |
| `included_students` | unsigned tinyint | **snapshot** of the plan at purchase |
| `extra_students` | unsigned tinyint | slots bought on top |
| `starts_at`, `ends_at` | timestamp | the paid-for window |
| `trial_ends_at` | timestamp | nullable |
| `cancelled_at` | timestamp | nullable — auto-renew off, still valid until `ends_at` |
| `auto_renew` | boolean | |

Index `(user_id, status)`, `(status, ends_at)` for the expiry sweep.

**`included_students` is copied onto the subscription, not read from the plan.**
Raising the plan's included count later must not silently change what an existing
subscriber already paid for, in either direction.

### `payments` — an append-only record of every attempt

| Column | Type | Notes |
|---|---|---|
| `user_id`, `subscription_id` | FK | |
| `gateway` | varchar(30) | `razorpay` |
| `gateway_order_id` | varchar(100) | unique — what we created |
| `gateway_payment_id` | varchar(100) | nullable, unique — what they paid with |
| `amount`, `currency` | | paise |
| `status` | enum | `created, paid, failed, refunded` |
| `paid_at` | timestamp | nullable |
| `payload` | json | the gateway's own response, kept verbatim |

Append-only, like `question_responses`. A failed payment is a row, not a gap.

---

## The rules

### 1. The trial is a subscription, not a special case

`RegisterStudent` already runs in one transaction. A `StartTrial` action joins it:
every new account gets a `trialing` subscription with `trial_ends_at = now + 7 days`
and two slots.

Making the trial an ordinary row means **one code path decides what a family can do**.
The alternative — a `trial_ends_at` on `users` and `if (trial) … else if (subscription)`
scattered around — is how this kind of feature rots.

### 2. Slots are checked when a child is added

`POST /students` asks the subscription, not the plan:

```
slots = subscription.included_students + subscription.extra_students
```

Over the limit returns **`STUDENT_LIMIT_REACHED`** (409) with the current count and
`can_add_slot`, so the app can offer the upgrade rather than just refusing - or, when
extra children are switched off, show that the plan is full without a dead-end button.

`StudentPolicy` already guards ownership and refuses deleting the last child; this is a
second, separate question and belongs beside it.

### 3. Buying a slot is a payment, not a toggle

Extra students are bought for the **remainder of the current cycle**, pro-rated, and
renew with it. Anything else means a family can add a child for a day, and it means the
renewal amount stops matching what they agreed to.

### 4. What happens when it lapses — the decision that matters

**Nothing is ever deleted.** History, points, badges and rank survive; the question is
only what the account can still *do*.

Three options, in increasing harshness:

| | Behaviour | Cost |
|---|---|---|
| **A. Read-only** | Progress, badges and boards stay visible. `POST /answers` returns `SUBSCRIPTION_REQUIRED`. | Clean and obvious. A child who forgot to renew is fully stopped. |
| **B. Capped** *(recommended)* | Everything works, but the feed serves a small number of questions a day (say 5) and premium questions are hidden. | Keeps a lapsed family practising and reminded daily; more code — a second cap beside `daily_cap`. |
| **C. Hard lock** | The app is a paywall until they pay. | Highest conversion pressure, worst experience for a 9-year-old who did nothing wrong. |

**B**, because the product's whole mechanic is a daily habit, and a habit you are locked
out of for a week is a habit you have lost. The cap is `config('quiz.subscription.lapsed_daily_limit')`,
so it can be tuned or set to `0` to become option A without a rewrite.

### 5. Losing slots must never lose a child

An account with four children whose extra slots lapse now has two slots and four kids.
**Do not delete, and do not choose for them.** The two oldest-by-`is_default`-then-id
children stay active; the rest are marked `status = 'inactive'` and the account is asked
to pick. An inactive child cannot answer, keeps everything, and is reactivated the
moment a slot is free.

This is the ugliest corner of the whole feature and it needs a test of its own.

### 6. Features — what each plan opens

*Added 2026-09-21.* Option B above was the whole story until plans had features: a
lapsed family could still play every mode, just five answers a day. Now each plan lists
the **features** it includes, and anything missing shows a 🔒 in the app and sends the
child to the plans page.

| | |
|---|---|
| The list | `App\Enums\Feature` — code, because every entry needs a server check to mean anything |
| Per plan | `plans.features`, a JSON list of codes, ticked in the admin plan form |
| Premium | still `plans.includes_premium`; `Plan::allows(Feature::PremiumQuestions)` reads it |
| Free tier | the plan whose code is `config('quiz.subscription.free_plan_code')` (`FREE`) — no prices, never sold |

**Who gets what** (`CurrentSubscription::featuresFor`):

- **Entitled** (trial or paid) → the plan's features **plus** the free ones. A paid plan can
  never offer less than paying nothing, whatever is ticked.
- **Entitled with no plan row** (a trial started before plans were seeded) → every feature
  but premium.
- **Lapsed, or no subscription** → the FREE plan's features. If that row is missing,
  `Feature::freeDefaults()`.

**Defaults.** Free: Daily Quiz, progress, journey, badges, leaderboards, daily reward.
Trial and Family: everything. All of it is editable in the admin panel, except the
Daily Quiz, which every plan has (`Plan::allows()`).

**The daily quiz is outside the lapsed allowance.** It neither spends nor is refused by
`lapsed_daily_limit` — it is already one set a day, and a child allowed five of its ten
questions would be shown a quiz they cannot finish. The allowance still applies to
anything else an admin makes free.

**Enforced on the server, drawn by the app.** `auth/me` returns `features`; the app draws
locks from it. The server refuses a locked feature with `FEATURE_LOCKED` (402, carrying
`feature`) whatever the app shows:

| Where | Feature |
|---|---|
| `GET /feed/next` | every filter is its own feature and all must be included: `mode=timed` → `timed_quiz`, `type=image_identify` → `photo_quiz`, any other `type` → `type_quiz`, `subject_id` → `subject_practice`; no filter → `random_quiz` |
| `GET /question-groups/{id}` | by type: `group_quiz`, `read_and_answer`, `watch_and_answer` (after the visibility 404) |
| `GET /daily-quiz`, `POST /daily-quiz/answers` | `daily_quiz` |
| `me/progress`, `me/stats` · `me/journey` · `me/badges` | `progress_stats` · `journey` · `badges` |
| `leaderboards`, `me/rank`, `me/top-ranks` · `toppers` | `leaderboards` · `toppers` |
| `rewards`, `rewards/daily/claim` · `me/review` | `daily_reward` · `review` |

Fixed routes use the `feature:<code>` middleware (`EnsureFeature`); the feed and the
groups check in their controllers. `POST /answers` is not gated: a feed answer needs a
reservation, and only an allowed `feed/next` makes one.

---

## Where it is enforced

Mirroring `Support\CurrentStudent`, a `Support\CurrentSubscription` resolves the
account's subscription once per request. Three enforcement points, and no others:

| Point | Question |
|---|---|
| `POST /students` | Is there a free slot? |
| `POST /answers` | Is this account within its daily allowance? |
| `ServeQuestions` | May this student be served `is_premium` questions? |

`GET /feed/next` and `GET /question-groups/{id}` **also** check the allowance, before
serving (changed December 2026): with `lapsed_daily_limit` at 0 a lapsed family would
otherwise be shown a question it can never answer. The apps open a "see plans" popup on
`SUBSCRIPTION_REQUIRED`. The daily quiz is unaffected. It also gates on **features** (rule 6): a way to play the plan does
not include is refused before anything is served.

---

## API

Public — the pricing page needs to be crawlable:

```
GET  /plans                     plans with all three prices, active only
```

Signed in:

```
GET  /subscription              plan, status, days left, slots used and free
POST /subscription/checkout     { plan_price_id, extra_students } -> a gateway order
POST /subscription/confirm      the browser's signed callback, best effort
GET  /subscription/payments     what this account has paid, newest first
```

`POST /subscription/cancel` (auto-renew off) is **not built**: nothing renews on its
own yet, so there is nothing to switch off.

Server to server:

```
POST /webhooks/{gateway}        signed. THE source of truth for what was paid.
```

**The webhook is authoritative, not the client callback.** A browser that never came
back from the payment page must still end up subscribed, and a client that claims a
payment it never made must not. `verify` is a convenience so the app can react
immediately; the webhook is what actually grants access.

Error codes: `STUDENT_LIMIT_REACHED`, `SUBSCRIPTION_REQUIRED`, `FEATURE_LOCKED`,
`PLAN_NOT_PURCHASABLE` (the trial), `PAYMENT_NOT_VERIFIED` (a callback whose signature
does not match), `PAYMENTS_UNAVAILABLE` (503, online payment is switched off - see
below) and `WEBHOOK_NOT_VERIFIED`.

---

## Money

- **Integer paise, everywhere.** No floats, no decimals in the database, no arithmetic
  in the client. `₹199.00` is `19900`.
- Amounts are **snapshotted** onto the payment and the subscription. A price change
  never rewrites what somebody was charged.
- A `PaymentGateway` contract (`App\Contracts`) with `RazorpayGateway` and
  `FakeGateway` implementations, so the gateway is one class.

---

## Paying online — built

1. `POST /subscription/checkout` (`StartCheckout`) writes a `payments` row with status
   `created` and asks the gateway for an order, in one transaction. The amount is the
   price's `totalFor(extra_students)` for a **whole cycle**; extra slots are not
   pro-rated yet.
2. The app opens Razorpay's hosted checkout with the order id and the **public** key
   (`useRazorpay` in the Nuxt app). The secret never leaves the server.
3. `POST /subscription/confirm` checks the browser's signature so the screen can say
   "you are subscribed" at once. A bad signature marks the payment `failed` and returns
   `PAYMENT_NOT_VERIFIED`.
4. `POST /webhooks/razorpay` is the source of truth. It checks the signature against the
   **raw** body, applies `payment.captured` / `order.paid`, and marks `payment.failed`.
   It answers 200 to anything it understood, so Razorpay does not retry for hours.

Steps 3 and 4 both run `ApplyPayment`, which is **idempotent**: it locks the payment
row, and whichever arrives second finds it already `paid` and stops. A renewal is added
on the end - the new cycle starts at the later of today and the current `ends_at`, so
nobody loses the time they have left. Every grant writes a `subscription_events` row.

`subscriptions:expire` runs daily at 00:20 and marks rows past `ends_at` as `expired`.
Access never depended on it - `isEntitled()` checks the date - it keeps the status
honest for the app and the admin filter.

### Which gateway a server uses

`GatewayResolver`, bound in `AppServiceProvider`:

| | Gateway |
|---|---|
| Running the test suite | `FakeGateway`, always - tests never reach Razorpay |
| `RAZORPAY_KEY` **and** `RAZORPAY_SECRET` set | `RazorpayGateway` |
| Neither, on `local` or `testing` | `FakeGateway` |
| Neither (or only one) anywhere else | `UnavailableGateway` - payments off, an error logged |

**The fake gateway must never run on a real server.** It signs with
`FakeGateway::SECRET`, which is in this repository, so anyone could forge a "paid"
callback or webhook and be given a plan for free. `UnavailableGateway` refuses every
checkout with `PAYMENTS_UNAVAILABLE` (503, before a payment row is written), answers
a browser confirmation the same way while leaving the payment as it was (the family may
have paid; the webhook settles it once the gateway is back), and refuses every webhook.
The "switched off" error is logged at most once an hour. Half a configuration counts as
none: it would otherwise fail in front of a parent mid-payment.

`RAZORPAY_WEBHOOK_SECRET` is the secret set on the webhook in Razorpay's dashboard, and
is separate from the API secret.

---

Indicative prices, for argument — the real numbers are a business decision and live in
the database:

| | Monthly | 6-monthly | Yearly |
|---|---|---|---|
| Family (2 children) | ₹199 | ₹999 | ₹1,699 |
| Each extra child | ₹99 | ₹499 | ₹849 |

---

## Admin — built

Three screens under **Selling** in the sidebar.

- **Plans** — ordinary CRUD. `included_students` is the number of children a plan
  covers. Ticking "new accounts start here" unticks every other plan, because two
  defaults makes "which plan does a new account get?" ambiguous.
- **Prices** — one row per plan per cycle. Amounts are typed in **rupees** and stored
  in **paise**: an admin entering 199 should not have to know the database keeps 19900.
- **Subscriptions** — not CRUD. A subscription belongs to an account that already has
  one, so the operations are *grant*, *extend* and *re-slot*. Search by name, email or
  phone, filter by status, then set plan, status, extra child slots and an end date.

**A reason is required on every grant.** A record of what changed but not why is half
an answer when somebody asks in six months.

### `subscription_events` — the history

Append-only, one row per change, shown newest-first on the account page.

| Column | Notes |
|---|---|
| `type` | trial_started, granted, extended, plan_changed, slots_changed, cancelled, expired, renewed |
| `summary` | a sentence, written when the change happened |
| `performed_by` | FK, null when the system did it |
| `performed_by_name` | **copied**, so the trail survives that administrator being deleted |
| `reason` | the administrator's own words |
| `changes` | before/after, so a row explains itself without the code that wrote it |

The name is stored as well as the id deliberately: `performed_by` nulls out if the
administrator is removed, and an audit trail that forgets who acted is not one.

A **payments** ledger screen is **not built** yet. Payments are visible to the family
(`GET /subscription/payments`) and each one that succeeds leaves a `subscription_events`
row, but an administrator cannot list or search them in the panel.

---

## App

**Built:**

- `/app/subscription` — status, days left, children used against slots, and what the
  plans cost. Reached from Profile. A lapsed family is told plainly that they can still
  answer N a day and that nothing they earned is gone.
- **Adding a child past the limit** shows the refusal as a prompt with a link to the
  plan page, not a red error. `STUDENT_LIMIT_REACHED` carries the numbers so the
  message is specific.
- The plan cards mark the **cheapest per month**, not the biggest number — working out
  that a year is better value is the shop's job, not a parent's.

- **The landing page has a pricing section**, server-rendered so the prices are in the
  crawlable HTML — "how much is it" is the first question a parent asks. Cycle tabs
  switch all the cards at once, and an offer shows as `₹1,699` beside a struck-through
  `₹2,388` with "Save 28%" and "You save ₹689".

- **Buying a plan** from `/app/subscription`: a checkout sheet for the cycle and extra
  children, then Razorpay's hosted checkout (`useRazorpay`).

**Not built:** the trial-countdown banner in the app shell.

---

## Milestones

**S1 — the model, no money.** Tables, `Plan`/`PlanPrice`/`Subscription`/`Payment`,
`StartTrial` on registration, `CurrentSubscription`, slot enforcement on
`POST /students`, the lapsed cap, `GET /plans` and `GET /subscription`. A backfill
migration giving every existing account a subscription. Fully testable with no gateway.

**S2 — taking money.** *Built:* the `PaymentGateway` contract, Razorpay, checkout,
confirm, webhook, the scheduled expiry sweep, the admin grant/extend screen. *Not
built:* automatic renewal (each cycle is paid by hand), cancel, refunds, pro-rated
extra slots, the admin payments ledger.

**S3 — the app.** Pricing on the landing page, the trial banner, `/app/subscription`,
the upgrade prompt where the child limit bites.

S1 is the bulk of the thinking and none of the risk. S2 is where credentials and a
Razorpay account are needed.

---

## Decisions taken

1. **Lapsed behaviour: the daily quiz only** (December 2026, was B with 5 a day).
   `config('quiz.subscription.lapsed_daily_limit')` is `0`: the daily quiz, once a day,
   is all a family without a plan can play. Raising it restores option B.
2. **Gateway: Razorpay**, behind the `PaymentGateway` contract, so a second gateway
   would be a new class rather than a new code path.

## Decisions still open

1. **Prices** — the table above is illustrative and seeded as such.
2. **Does the trial need an account at all?** Today registration creates an account and
   a child before anything can be practised. The public taster already lets a visitor
   answer two questions with no account, so the trial is deliberately *after*
   registration — but it is worth confirming that is the funnel you want.
3. **GST.** Prices above are what a parent pays. Whether the platform is registered and
   must show tax separately changes the invoice, not the schema — but it changes it
   early or expensively.
