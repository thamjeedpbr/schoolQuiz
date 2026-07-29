# Subscriptions — design

**Status: S1 built. S2 and S3 not started.** Written before any code so the schema and
the rules could be argued with cheaply; the decisions taken are recorded at the foot.

## What we are selling

One subscription per **account**, not per child. A family buys access once and their
children study under it — which is the only shape that makes sense given that an
account already holds one or more students.

Every plan includes **two student slots**. A family with a third child buys extra slots
on the same billing cycle.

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
| `amount` | unsigned int | **in paise**, never a float — see *Money* below |
| `extra_student_amount` | unsigned int | paise, per extra child, same cycle |
| `currency` | char(3) | `INR` |
| `is_active` | boolean | |

Unique `(plan_id, period)`. The trial plan has no prices.

A yearly price is a **separate row**, not a monthly price × 12. Discounting the longer
cycle is the whole reason to offer it, and that discount is a number somebody decides,
not a formula.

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

Over the limit returns **`STUDENT_LIMIT_REACHED`** (409) with the current count and the
price of one more slot, so the app can offer the upgrade rather than just refusing.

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

---

## Where it is enforced

Mirroring `Support\CurrentStudent`, a `Support\CurrentSubscription` resolves the
account's subscription once per request. Three enforcement points, and no others:

| Point | Question |
|---|---|
| `POST /students` | Is there a free slot? |
| `POST /answers` | Is this account within its daily allowance? |
| `ServeQuestions` | May this student be served `is_premium` questions? |

`GET /feed/next` deliberately does **not** gate — a lapsed family should see the
question and be told they have run out after answering, not stare at a paywall where a
question should be.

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
POST /subscription/verify       client-side confirmation, best effort
POST /subscription/cancel       auto-renew off; access continues to ends_at
```

Server to server:

```
POST /webhooks/{gateway}        signed. THE source of truth for what was paid.
```

**The webhook is authoritative, not the client callback.** A browser that never came
back from the payment page must still end up subscribed, and a client that claims a
payment it never made must not. `verify` is a convenience so the app can react
immediately; the webhook is what actually grants access.

New error codes: `STUDENT_LIMIT_REACHED`, `SUBSCRIPTION_REQUIRED`,
`SUBSCRIPTION_LIMIT_REACHED`, `PAYMENT_FAILED`.

---

## Money

- **Integer paise, everywhere.** No floats, no decimals in the database, no arithmetic
  in the client. `₹199.00` is `19900`.
- Amounts are **snapshotted** onto the payment and the subscription. A price change
  never rewrites what somebody was charged.
- A `PaymentGateway` contract with a `Razorpay` implementation, so the gateway is one
  class and a fake one serves the tests. **No gateway credentials are needed to build
  everything up to checkout**, which is why the milestones below split there.

Indicative prices, for argument — the real numbers are a business decision and live in
the database:

| | Monthly | 6-monthly | Yearly |
|---|---|---|---|
| Family (2 children) | ₹199 | ₹999 | ₹1,699 |
| Each extra child | ₹99 | ₹499 | ₹849 |

---

## Admin

Plans, prices and subscriptions join the existing Blade CRUD — `plans` and
`plan_prices` are ordinary screens the shared `CrudController` already covers.

Two screens that are not plain CRUD:

- **Subscriptions** — search by account, see status and expiry, **grant or extend**
  manually. Support will need this on day one: a family who paid by bank transfer, a
  refund, a goodwill extension.
- **Payments** — a read-only ledger with the gateway ids, for reconciliation.

Only `admin` and `super_admin`; a `content_editor` has no business seeing what families
pay.

---

## App

- **Landing page** — a real pricing section. It is SEO-valuable and it is the question
  every parent asks first.
- **Trial banner** in the app shell: "5 days left" with a link, shown only while
  `trialing`.
- `/app/subscription` — current plan, renewal date, slots used, change plan, cancel.
- **Adding a third child** hits `STUDENT_LIMIT_REACHED` and the form turns into the
  offer, with the price already filled in — not a dead end with an error.
- Checkout is the gateway's own sheet; we never touch card details.

---

## Milestones

**S1 — the model, no money.** Tables, `Plan`/`PlanPrice`/`Subscription`/`Payment`,
`StartTrial` on registration, `CurrentSubscription`, slot enforcement on
`POST /students`, the lapsed cap, `GET /plans` and `GET /subscription`. A backfill
migration giving every existing account a subscription. Fully testable with no gateway.

**S2 — taking money.** The `PaymentGateway` contract, Razorpay, checkout, webhook,
renewal, the scheduled expiry sweep, the admin grant/extend screen.

**S3 — the app.** Pricing on the landing page, the trial banner, `/app/subscription`,
the upgrade prompt where the child limit bites.

S1 is the bulk of the thinking and none of the risk. S2 is where credentials and a
Razorpay account are needed.

---

## Decisions taken

1. **Lapsed behaviour: B, the small daily cap.** `config('quiz.subscription.lapsed_daily_limit')`,
   default 5. Setting it to `0` makes it option A (read-only) with no code change.
2. **Gateway: deferred.** S1 is built behind a `PaymentGateway` contract with a fake
   implementation, so nothing in the model, the trial or the enforcement depends on
   which gateway is eventually chosen.

## Decisions still open

1. **Prices** — the table above is illustrative and seeded as such.
2. **Gateway** — Razorpay, Cashfree or PhonePe, decided at S2.
4. **Does the trial need an account at all?** Today registration creates an account and
   a child before anything can be practised. The public taster already lets a visitor
   answer two questions with no account, so the trial is deliberately *after*
   registration — but it is worth confirming that is the funnel you want.
5. **GST.** Prices above are what a parent pays. Whether the platform is registered and
   must show tax separately changes the invoice, not the schema — but it changes it
   early or expensively.
