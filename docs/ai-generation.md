# AI question generation

The third door into the question bank, after the form and the Excel import.
An editor describes what they need, a model writes drafts, a human reviews every
one and confirms — and only then does anything enter the bank, **always as a
draft**, published later through the ordinary workflow. The AI can propose;
only people publish.

**Where it lives:** *Content → Questions → **Generate with AI***, beside *Import
from Excel*. All three doors into the bank sit on the question bank screen
rather than in the sidebar — a sidebar entry per door read as though the panel
held more than one bank. **AI models** is in turn a setting of the generator, so
it hangs off that screen instead of standing at the same level as the bank
itself.

## Models are data, not code

`ai_models` is a registry an administrator edits from the **AI models** card on
the generate screen: a display name, a provider, the provider's model id and an
API key. Adding a model, rotating a key or switching the default is a panel
edit, not a deploy.

- The **provider list** is the only part that is code — `Enums\AiProvider` plus
  the drivers under `Services/Ai/Drivers`, all speaking through the
  `AiProviderDriver` contract (two strings in, text + token counts out).
- **API keys are encrypted at rest** (Laravel's `encrypted` cast — the app's
  first) and write-only: never rendered back into a form, never serialised
  (`$hidden`). A blank key on edit means "keep the stored one".
- A **Test connection** button sends one trivial prompt on the stored key, so a
  bad key is found at setup time, not mid-batch.
- **Model id is free text with suggestions**, never a fixed list: providers add
  and retire ids constantly, and a new model should be usable the day it ships.

### Providers

| Provider | Driver | Free tier |
|---|---|---|
| `anthropic` | `AnthropicDriver` — its own request shape | no |
| `gemini` | `GeminiDriver` — its own request shape | yes |
| `openai` | `OpenAiCompatibleDriver` | no |
| `openrouter` | ” — one key, many models | yes |
| `groq` | ” — fast, generous limits | yes |
| `deepseek` | ” | signup credit |
| `github_models` | ” — on a GitHub token | yes |

Most providers serve **OpenAI's `/chat/completions` shape**, so they share one
driver and differ only in three facts carried on the enum: the base URL, whether
the output cap is called `max_tokens` or `max_completion_tokens` (OpenAI renamed
it; the gateways reject the new name), and whether `response_format:
json_object` is honoured — it is only sent where every model on the platform
supports it, because an unsupported request is a hard 400. The generator's
parser strips fences and tolerates a chatty reply anyway, so JSON mode is an
optimisation, not a requirement.

**Adding another OpenAI-compatible gateway is one enum case and no code.** Only
a provider with its own request shape needs a driver.

Those URLs live on the enum rather than in `config/quiz.php` deliberately: they
are not tunable knobs, they are part of what the provider *is*. Changing one is
changing which service you are talking to.

A gateway can also answer **HTTP 200 with an error in the body** — out of free
quota, or no route to that model — so the shared driver checks for that as well
as the status code. Otherwise the failure would surface much later as
"the model returned no questions".

## Without an API key: the prompt builder

*Content → Questions → Import from Excel → **Build a prompt***.

Free tiers run out, and an editor should not be blocked when they do. This
screen takes the same filters as the generator and produces a prompt to paste
into ChatGPT, Gemini or anything else. By default the prompt asks the model to
**build the `.xlsx` itself** — the template's header names in row 1 of a single
sheet, every cell as text — so the download uploads through the ordinary importer
as it is. Chats that cannot make files pick *a table to copy and paste* instead
(and the file prompt falls back to that on its own). No key, no queue, no new code path
into the bank.

`Services\Import\ImportPromptBuilder` shares its framing with the API generator
(`Support\QuestionPromptContext`), so both doors describe a good LSS/USS
question identically. Two decisions carry it:

- **Tab-separated, not CSV,** when the reply is a table. A pasted TSV block lands in separate columns in
  Excel and Sheets with no import dialog; pasted CSV lands in one column. It
  also survives the commas *inside* our cells — `blanks` is a comma-separated
  list of accepted answers, which would tear a CSV row apart.
- **Only the columns that type needs.** The reader matches headers by name and
  ignores position and absences, so a match question's prompt never mentions
  `option_1`. Fewer columns is far fewer chances for a model to lose count of
  its tabs — the one failure that produces a *wrong* sheet rather than a
  rejected one.

The prompt spells out fixed values literally (`subject: always MATHS`) rather
than describing them, and ends with a **worked example row** — two rows when
both languages are asked for, sharing a `group` code that becomes a real
`translation_group_id` on import.

That example is also the test: `ImportPromptTest` builds a prompt, saves the
example it shows the model as a spreadsheet, and imports it. Nothing else would
notice the prompt and the importer drifting apart — the prompt would keep
looking sensible while every sheet built from it was silently rejected.

## Who may do what

Mirrors the Excel import exactly:

| | admin / super_admin | content_editor |
|---|---|---|
| Generate, review, confirm drafts | ✓ | ✓ (gated by `QuestionPolicy::create`) |
| Manage models and keys | ✓ (`AiModelPolicy`) | ✗ — the card is hidden and the routes 403 |
| Publish the resulting questions | ✓ | ✗ — same as every other draft |

## The batch lifecycle

One "Generate" click is one `ai_generation_batches` row, kept forever as the
audit of what the AI wrote, what it cost, and who let it in:

```
pending → generating → ready
                     → partially_failed   (some chunks failed; review what survived)
                     → failed             (nothing produced; the reason is stored)
        ready / partially_failed → confirmed | discarded
```

Generation runs in `Jobs\GenerateAiQuestions` — **the app's first queued job**,
so a worker must be running (`php artisan queue:work`, database driver). The
batch page polls a tiny status route every 3 s and reloads when the job
settles; the `failed()` hook guarantees a crashed job lands the batch in
`failed` rather than leaving the page spinning forever. The requested count is
split into chunks (`quiz.ai.chunk_size`, default 10 per API call) because one
giant call for 50 questions times out and truncates. **One try only**: a retry
would spend the same tokens twice; the honest recovery is a new batch.

Database driver, no Horizon, no Redis. In production the worker is **scheduled**
rather than supervised (`queue:work --stop-when-empty` every minute), because the
app is deployed to shared hosting where cron is all there is; the README covers
the VPS alternative.

One thing must hold, and a test asserts it: **`retry_after` on the queue connection
has to exceed the job's `$timeout`** (960 > 900). `retry_after` is when the queue
stops waiting and offers a reserved job to another worker; set below the timeout, a
batch still calling the provider at 91 seconds is handed to a second worker, which
— with `tries = 1` — instantly marks it failed while the first worker is still
running and about to write perfectly good drafts. A single worker hides the bug
entirely, because a busy worker never polls.

On shared hosting, also watch the host's limit on long CLI processes: a large batch
runs for minutes, and a reaped process lands the batch in `failed`. Lower
`AI_MAX_COUNT` until a batch finishes comfortably inside that limit — several small
batches are equivalent, and a human reviews each separately regardless.

## What the model is asked

`Services\Ai\QuestionGenerator` builds the prompt from data, not hard-coding:
the Kerala LSS/USS framing, the chosen class ("any class" allowed — same null
semantics as the bank), subject, topic, exam pattern, difficulty, the editor's
free-text instructions, and up to `quiz.ai.sample_questions` real bank
questions matching the same filters, so generated Malayalam reads like the
existing Malayalam. It demands strict JSON in a per-type schema.

**Bilingual runs ask for both languages inside one object** — same option
order, shared `correct` indexes — so the pair is born linked: on confirm both
halves get one `translation_group_id`, exactly like the importer's `group`
column. `image_identify` is refused outright (the AI cannot attach the
picture).

## Nothing skips the gate

Every draft goes through the **same validation the importer uses** —
`ValidQuestionPayload` plus the option/blank/pair checks, now shared in
`Support\QuestionRowAssembler` so a question cannot enter the bank in two
shapes depending on the door. A draft that fails is kept and shown with its
problem, pre-unticked — never silently dropped. Drafts whose exact body already
exists for that class and medium are flagged as duplicates. The reviewer can
fix wording, options, accepted answers and explanations inline; confirm
re-validates the edited drafts and is **all-or-nothing** inside a transaction,
then saves through the same `SaveQuestion` as the form and the importer.

## Knobs

All in `config/quiz.php` under `ai`: `chunk_size`, `max_count` (per-batch cap,
default 50), `timeout_seconds`, `max_output_tokens`, `temperature`,
`sample_questions`. Token spend per batch is recorded
(`prompt_tokens` / `completion_tokens`) and shown on the history screen.
