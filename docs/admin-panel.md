# Admin panel

Server-rendered **Blade** at `/admin`, with session login and Tailwind via Vite. No admin
package, no SPA, and **no admin endpoints on the API** — administration and the student
API share models, Actions and validation, and nothing else.

## Getting in

```bash
npm install && npm run build      # after any panel change; commit public/build with it
php artisan migrate --seed
```

Create the first administrator:

```bash
php artisan tinker --execute='
$u = App\Models\User::firstOrCreate(["email" => "admin@example.com"],
        ["name" => "Admin", "password" => "change-me", "status" => "active"]);
$u->syncRoles(["admin"]);'
```

Roles that may sign in: `admin`, `super_admin`, `content_editor`. A student account is
refused even with the right password, and the failure message is identical either way so
it cannot be used to discover which accounts exist.

## Who may change what

`AdminPolicy` holds the one list, by model. The routes enforce it
(`can:manage-records,{model}` on create, store, edit, update and destroy), the screens hide
what would be refused, and the AI connector asks the same list (`PanelForm::allows`).

| | admin / super_admin | content_editor |
|---|---|---|
| Classes, subjects, topics (`manageTaxonomy`) | ✓ | ✓ |
| Questions, question groups, AI drafts | ✓ | ✓ - but not publish or archive (`QuestionPolicy`) |
| Exam categories, banners, levels, badges, rewards, schools, geography (`manageSystem`) | ✓ | listings only |
| Plans, prices, subscriptions (`manageSystem`) | ✓ | ✗ - not even to read; the menu links are hidden |
| Students: look up, suspend, restore | ✓ | ✓ |
| Help desk | ✓ | ✓ |
| Settings, WhatsApp, push, AI models | ✓ | ✗ |

A new panel route that changes something needs an ability on it:
`tests/Feature/Admin/PanelPermissionsTest.php` fails until it has one, or is listed there
as open on purpose.

## Screens

| Section | Screens |
|---|---|
| **Content** | Questions, Classes, Subjects, Topics, Exam categories, Home banners |
| **Schools** | Schools, States, Districts, Sub districts |
| **Students** | Students (read-mostly) — children on parent accounts |
| **Reports** | Question bank counts, Leaderboards, Subject activity, School activity, Question quality |
| **Selling** | Subscriptions, Plans, Prices |
| **Gamification** | Levels, Badges, Rewards |

The dashboard shows question-bank and activity counts, what needs attention (help desk
messages, published questions nobody has verified, drafts), answers a day over two weeks,
the questions students get wrong most often — usually a mis-tagged difficulty or a bad
answer key — and drafts waiting to go live.

## Deleting

Most of these tables cascade: a class or a subject takes every question under it. So a
record in use is refused with the reason and switched off (Active) instead.
`CrudController::deletionBlockedBy()` is the hook; a new CRUD screen whose table anything
points at must override it (`tests/Feature/Admin/PanelSafetyTest.php`).

## Shared look

Buttons, cards, inputs and pills are the classes in `resources/css/app.css` (`btn
btn-primary`, `card`, `input`, `pill`, `row-action`), in the house purple (`brand-*`). Use
them rather than repeating utilities. Run `npm run build` after changing a view
and commit `public/build`: the live deploy copies what is in git and builds nothing.

- `data-confirm="Question?"` (and `data-confirm-button`) on a form asks first, in the
  panel's own dialog.
- `data-guard` on a form warns before unsaved changes are lost and ignores a second click
  on Save. `x-admin.form-shell` has it already.

## Questions

The one screen with a workflow beyond plain CRUD.

- A question is written in **one medium**. Enter the Malayalam and English versions as two
  separate questions, then link them at the bottom of the edit screen so a student who
  answers one is never served the other.
- Options carry the answer key: tick every correct one. Six rows are always shown; leave
  the ones you don't need blank and they are discarded on save. True/false is held to
  exactly two options with exactly one correct.
- An **image** can be attached to any question, which is what the image-identification
  type needs. Uploading again replaces the previous picture.
- Match pairs and fill-in-the-blank answers are entered further down the same form.
  For blanks, separate alternative spellings with a comma — `180, one hundred eighty` —
  and any of them counts as correct.
- New questions start as **draft**. Nothing reaches students until Publish, which is
  admin-only. Delete
  archives rather than removes, so past answers and question-quality stats survive.

## Bulk import

Questions have a screen: **Questions → Import from Excel**. It carries a downloadable
template with one filled-in example row per question type, the column reference on
the page itself, and an upload form. A bad row is skipped and reported by line
number; re-uploading a corrected sheet updates rather than duplicates.

Content editors may use it — importing is writing questions, and **everything lands
as a draft whatever the sheet says**. That is enforced in the importer, not the
screen: an editor cannot publish through the form, so a `status` column in a
spreadsheet must not be the back door.

### Working on a group's questions

A question group's edit screen lists its questions with their status. Each one can be
viewed (options and right answer), edited, published, unpublished, verified or
un-verified there, singly or by ticking several. The rules are the question bank's own
(`ReviewGroupQuestions`, `QuestionPolicy`): editors verify, only administrators publish,
and students see a question only when it is both published and verified.

### Linking the two language versions

A question written in Malayalam and in English is **two rows**, tied together by the
`group` column: put the same word on both — `KERALA-CAPITAL`, or anything at all. The
value is thrown away after the import; it exists only to say "these two rows are one
question". The template carries a worked pair to copy.

A child is served whichever row matches their medium, and answering it retires the
twin, so switching medium never hands them the same question twice. Leave `group`
blank for a question that exists in one language only.

The two rows need not be next to each other — linking happens after the whole sheet is
read, because a sheet sorted by subject splits every pair. Two rows in the **same**
language sharing a group are refused by line number: they cannot be translations of
each other, and linking them would retire a question the student never saw.

Questions already in the bank can also be linked by hand from the question's edit
screen.

One trap the importer absorbs so nobody meets it: Excel stores the literal words
TRUE/FALSE as boolean cells, which would otherwise delete the second option of every
true/false question. The reader puts the words back.

Both importers also exist as console commands, for whoever has shell access:

```bash
php artisan schools:import storage/app/schools.xlsx
php artisan questions:import storage/app/lss-2024.xlsx
```

## Home banners

The promotional cards at the top of the student home screen, and the only thing an
administrator can put in front of a child that is not a question.

A banner is **words, a link, and an optional cut-out illustration** — never a finished
poster. The card itself is drawn by the app in the house palette. That is a deliberate
constraint rather than a missing feature:

- the words stay **translatable** and stay real text, so they wrap on a small phone and
  can be read aloud;
- nothing in the payload can set a colour, so a banner cannot make the home screen look
  like somebody else's product. The API sends no styling at all, and a test asserts the
  payload's keys to keep it that way.

**When tapped, open** is a dropdown of the screens a notification can open (Daily Quiz, a
question group, Rankings, Plans…), plus *Another address…* for anything else. The choice
is stored as a path in `link_url` (`Support\BannerLink`), which every released app
already opens, so nothing changed in the API. Two are left out: Home, where the banner
already is, and the help desk, which the website has no page for. A question group must
be in the banner's exam category, have questions and be live when the banner starts.
Banners are not aimed at a class or medium, so some children who see one may be unable
to open its group.

**Animation when tapped** names an animation the apps draw themselves
(`Enums\BannerAnimation`, so far `republic_day`), played over the page as it opens. The API
sends only the name; an app that does not know it plays nothing. A picture can move by
itself too: animated WebP and animated PNG are stored untouched. GIF is refused, and the
Android app cannot draw an SVG banner.

A typed address is either an in-app path (`/app/play`) or a full `https://` address;
anything else is rejected at validation. A banner with no link is a notice, and the app then
draws no button — a button that does nothing is worse than no button.

**Runs** are optional on both ends: blank start means "on as soon as it is active",
blank end means "until switched off". The listing's *On air* column answers the only
question that matters — is a child seeing this right now — because "active" and
"visible" stop being the same thing the moment dates are involved.

Several live banners share one slot and become a swipeable strip, in `order`. They do
not rotate on a timer: a card that moves on its own is a card a child taps just as it
changes.

## Exam categories

Tick the classes that belong to LSS, USS, NMMS or anything you add. **That is the whole
rule** — a student's category follows from their class, so someone moving from class 4 to
class 5 moves from LSS to USS on their own. Where a class is ticked against more than one
category, the lowest order wins. A family that chose a category keeps it.

**Uses classes** is off for an exam with no school class (PSC, CAT): no class is asked
for, nothing is limited by class, and there is no class leaderboard. Turning it off
clears the ticked classes.

Each category is its own track. The sidebar's **Working on** picks the one the panel works
on (LSS by default): questions, sets, subjects, topics, levels, banners, the dashboard,
students and reports show and save only that category. Schools, geography, plans and the
help desk are shared.

## Timed Quiz lists

Subjects and exam categories each have a **Show in Timed Quiz** tick (on by default).
It decides what a student can filter a Timed Quiz by, and an unticked subject is left
out of timed runs altogether. It changes nothing in the other quizzes. An option with
no question behind it for that student is hidden on its own.

## Students

Deliberately read-mostly: look a student up, see their subject bands and recent answers,
suspend or restore the account. Points, level and progress are derived from what the student
actually did and are not editable — editing them would corrupt the leaderboards and the
audit trail in `question_responses`.

A student here is a *child on an account*, so the list shows the parent's email and
phone for support, and searching matches either.

## Subscriptions

Plans and prices are ordinary CRUD. Prices are typed in **rupees** and stored in
**paise**, so nobody has to think in hundredths.

Each price has an optional **"Was"** figure — the base price, shown struck through on
the pricing page with the percent off worked out. It must be **higher** than the price
or the form rejects it; a discount that is not one is a lie told in the shop window.
Leave it blank when nothing is on offer.

### Adding a subscription to an account

The subscriptions list shows **every family account**, including ones with no
subscription at all — those are the ones somebody needs to find in order to give them
one. Filter by **No subscription** to see just them.

1. **Selling → Subscriptions**
2. Search by name, email or phone
3. **Add subscription** (or **Manage** if they already have one)
4. Set the **plan**, the **price** (which cycle they are paying on), the **status**,
   any **extra child slots**, and the date access runs to
5. Type a **reason** and save

The price is optional — a goodwill grant or a school given a term has no price behind
it — but recording it is what makes the account say *what* they pay and on what cycle,
and it is what a renewal would rebuild the amount from. A price belonging to a
different plan is dropped rather than recorded, because storing it would say this
family pays for something they are not on.

The subscriptions screen is not CRUD: an account already has a subscription, so the
operations are grant, extend and change the child-slot count. **A reason is required**,
and every change is recorded — with the administrator's name copied, not just their id,
so the history survives that administrator being deleted.

Support needs this before any payment gateway exists: a family who paid by bank
transfer, a refund, a goodwill extension, a school given a term.

## Reports

All four read `daily_student_stats` or the cached counters on `questions` — never
`question_responses`, which grows without bound and is the audit trail rather than a
reporting table.

**Question quality** is the one to check regularly: a question almost nobody answers
correctly usually has a mis-tagged difficulty or a wrong answer key, and this sorts them
worst-first.

**Leaderboards** shows any scope and period. If a board looks empty, it has not been built
yet. How often boards are rebuilt - up to every minute - is chosen under System → Settings
→ Leaderboards, which also shows each group's last rebuild and has a Refresh now button
(see [ranking.md](ranking.md)). `php artisan quiz:rebuild-leaderboards` rebuilds by hand.

## How it is built

Reuse is the point, so the panel is small:

| Piece | Does |
|---|---|
| `Concerns\CrudController` | list/create/store/edit/update/delete for the eleven screens that are the same screen with different columns |
| `AdminController` | view and redirect helpers |
| `EnsureAdmin` middleware | role gate on every panel route |
| `AdminPolicy` + the `manage-records` gate | who may change which simple record |
| `AdminNavServiceProvider` | the sidebar, defined once |
| `<x-admin.table>` | listing markup, empty state, pagination |
| `<x-admin.field>` | every input type, with errors and old-input restoration |
| `<x-admin.translatable>` | bilingual JSON fields — class names, subject names |
| `<x-admin.form-shell>` | create-or-update form, CSRF, method spoofing, buttons |

Only **Questions** and **Students** have bespoke controllers, because they genuinely
differ. Everything else declares a model, a route name, a label and its validation rules.

`BaseFormRequest` serves both front doors: it returns the JSON error envelope when the
caller expects JSON, and an ordinary redirect-back-with-errors for the panel. The same
`StoreQuestionRequest` and `SaveQuestion` used by the panel are what the seeders use.

## Settings

**System → Settings** is one form shown as tabs: Questions, Leaderboards, Sign-up and
WhatsApp, App, Storage. Save keeps every tab. Each section keeps its own id, so a link such
as `/admin/settings#storage` opens the right tab. A new setting goes on the tab it belongs to.
