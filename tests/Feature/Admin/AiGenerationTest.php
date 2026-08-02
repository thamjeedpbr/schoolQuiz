<?php

declare(strict_types=1);

use App\Enums\AiBatchStatus;
use App\Enums\AiProvider;
use App\Enums\ContentStatus;
use App\Jobs\GenerateAiQuestions;
use App\Models\AiGenerationBatch;
use App\Models\AiModel;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use App\Services\Ai\DriverFactory;
use App\Services\Ai\Drivers\AnthropicDriver;
use App\Services\Ai\Drivers\GeminiDriver;
use App\Services\Ai\Drivers\OpenAiCompatibleDriver;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->admin = User::factory()->admin()->create();
    $this->editor = tap(User::factory()->create(), fn ($u) => $u->syncRoles(['content_editor']));

    $this->model = AiModel::factory()->create(['is_default' => true]);
    $this->subject = Subject::query()->firstOrFail();
});

/** A batch row ready to be run by the job. */
function aiBatch(array $overrides = []): AiGenerationBatch
{
    return AiGenerationBatch::query()->create([
        'ai_model_id' => test()->model->id,
        'requested_by' => test()->admin->id,
        'status' => AiBatchStatus::Pending,
        'count' => 2,
        'mediums' => ['ml', 'en'],
        'type' => 'mcq',
        'difficulty' => 'easy',
        'grade_id' => null,
        'subject_id' => test()->subject->id,
        ...$overrides,
    ]);
}

/** What Anthropic answers when asked for one bilingual MCQ. */
function anthropicReply(array $questions): array
{
    return [
        'content' => [['type' => 'text', 'text' => json_encode(['questions' => $questions])]],
        'usage' => ['input_tokens' => 120, 'output_tokens' => 350],
    ];
}

function bilingualMcq(): array
{
    return [
        'correct' => [1],
        'ml' => [
            'question' => 'കേരളത്തിന്റെ തലസ്ഥാനം ഏത്?',
            'explanation' => 'തിരുവനന്തപുരം ആണ്.',
            'options' => ['തിരുവനന്തപുരം', 'കൊച്ചി', 'കോഴിക്കോട്', 'തൃശൂർ'],
        ],
        'en' => [
            'question' => 'What is the capital of Kerala?',
            'explanation' => 'It is Thiruvananthapuram.',
            'options' => ['Thiruvananthapuram', 'Kochi', 'Kozhikode', 'Thrissur'],
        ],
    ];
}

describe('the model registry', function () {
    it('gives each provider its own driver', function () {
        $factory = new DriverFactory;

        expect($factory->for(AiProvider::Anthropic))->toBeInstanceOf(AnthropicDriver::class)
            ->and($factory->for(AiProvider::Gemini))->toBeInstanceOf(GeminiDriver::class);
    });

    it('routes every OpenAI-compatible provider through the one driver', function () {
        $factory = new DriverFactory;

        $compatible = collect(AiProvider::cases())->filter(fn ($p) => $p->isOpenAiCompatible());

        // The point of the shared driver: adding a gateway is an enum case.
        expect($compatible)->toHaveCount(5);

        foreach ($compatible as $provider) {
            expect($factory->for($provider))->toBeInstanceOf(OpenAiCompatibleDriver::class)
                ->and($provider->baseUrl())->toStartWith('https://');
        }
    });

    it('calls each gateway at its own address, with the token name it accepts', function () {
        Http::fake(['*' => Http::response([
            'choices' => [['message' => ['content' => '{"questions":[]}']]],
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5],
        ])]);

        foreach ([AiProvider::OpenAi, AiProvider::Groq, AiProvider::OpenRouter] as $provider) {
            $model = AiModel::factory()->create(['provider' => $provider, 'model_id' => 'x']);

            try {
                (new OpenAiCompatibleDriver)->generate($model, 'system', 'user');
            } catch (\RuntimeException) {
                // An empty question list is the generator's problem, not the driver's.
            }

            Http::assertSent(function ($request) use ($provider): bool {
                if ($request->url() !== $provider->baseUrl().'/chat/completions') {
                    return false;
                }

                // OpenAI renamed the cap; the gateways reject the new name.
                return array_key_exists($provider->maxTokensParam(), $request->data())
                    && array_key_exists('response_format', $request->data()) === $provider->supportsJsonMode();
            });
        }
    });

    it('surfaces an error a gateway returns inside a 200 response', function () {
        Http::fake(['*' => Http::response([
            'error' => ['message' => 'No endpoints found for this model.'],
        ])]);

        $model = AiModel::factory()->create(['provider' => AiProvider::OpenRouter]);

        expect(fn () => (new OpenAiCompatibleDriver)->generate($model, 's', 'u'))
            ->toThrow(RuntimeException::class, 'No endpoints found');
    });

    it('stores the API key encrypted and never serialises it', function () {
        $raw = DB::table('ai_models')->where('id', $this->model->id)->value('api_key');

        expect($raw)->not->toContain($this->model->api_key)
            ->and($this->model->fresh()->api_key)->toStartWith('sk-test-')
            ->and($this->model->toArray())->not->toHaveKey('api_key');
    });

    it('keeps the stored key when the edit form leaves it blank', function () {
        $original = $this->model->api_key;

        $this->actingAs($this->admin)
            ->put(route('admin.ai-models.update', $this->model), [
                'name' => 'Renamed',
                'provider' => 'anthropic',
                'model_id' => 'claude-test-2',
                'api_key' => '',
            ])
            ->assertRedirect(route('admin.ai-models.index'));

        expect($this->model->fresh())
            ->name->toBe('Renamed')
            ->api_key->toBe($original);
    });

    it('is admin only - a content editor may generate but not touch the keys', function () {
        $this->actingAs($this->editor)->get(route('admin.ai-models.index'))->assertForbidden();
        $this->actingAs($this->editor)->get(route('admin.ai.generate'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.ai-models.index'))->assertOk();
    });

    it('allows exactly one default model', function () {
        $second = AiModel::factory()->create();

        $this->actingAs($this->admin)
            ->put(route('admin.ai-models.update', $second), [
                'name' => $second->name,
                'provider' => 'anthropic',
                'model_id' => $second->model_id,
                'is_default' => '1',
            ]);

        expect($second->fresh()->is_default)->toBeTrue()
            ->and($this->model->fresh()->is_default)->toBeFalse();
    });
});

describe('reaching the generator', function () {
    /*
     * The sidebar entries were removed - all three doors into the bank now sit
     * on the question bank screen - so this button is the ONLY way in. If it
     * ever disappears the feature is unreachable while every other test still
     * passes, which is exactly the sort of break nothing else would catch.
     */
    it('is linked from the question bank, beside the Excel import', function () {
        $this->actingAs($this->editor)
            ->get(route('admin.questions.index'))
            ->assertOk()
            ->assertSee(route('admin.ai.generate'))
            ->assertSeeInOrder(['Generate with AI', 'Import from Excel']);
    });

    it('carries the model registry for an administrator, and hides it from an editor', function () {
        $this->actingAs($this->admin)
            ->get(route('admin.ai.generate'))
            ->assertOk()
            ->assertSee(route('admin.ai-models.index'));

        // Editors generate with a model; only administrators see the keys.
        $this->actingAs($this->editor)
            ->get(route('admin.ai.generate'))
            ->assertOk()
            ->assertDontSee(route('admin.ai-models.index'));
    });
});

describe('requesting a batch', function () {
    it('creates a pending batch and queues the job', function () {
        Queue::fake();

        $this->actingAs($this->editor)
            ->post(route('admin.ai.generate.store'), [
                'ai_model_id' => $this->model->id,
                'count' => 5,
                'type' => 'mcq',
                'difficulty' => 'easy',
                'mediums' => ['ml'],
                'subject_id' => $this->subject->id,
            ])
            ->assertRedirect();

        $batch = AiGenerationBatch::query()->sole();

        expect($batch->status)->toBe(AiBatchStatus::Pending)
            ->and($batch->requested_by)->toBe($this->editor->id);

        Queue::assertPushed(GenerateAiQuestions::class, fn ($job) => $job->batchId === $batch->id);
    });

    it('refuses image identification - the AI cannot attach the picture', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.ai.generate.store'), [
                'ai_model_id' => $this->model->id,
                'count' => 5,
                'type' => 'image_identify',
                'difficulty' => 'easy',
                'mediums' => ['ml'],
                'subject_id' => $this->subject->id,
            ])
            ->assertSessionHasErrors('type');
    });
});

describe('the generation job', function () {
    it('gives the queue longer to wait than the job may take', function () {
        // retry_after is when the queue stops waiting and offers a reserved job
        // to another worker. Below the job's own timeout, a batch still calling
        // an AI provider gets handed to a second worker, which - with tries = 1 -
        // instantly marks it failed while the first worker is still working and
        // about to write perfectly good drafts.
        //
        // A single worker hides this, because a busy worker never polls. That is
        // precisely why it survives development and shows up in production, and
        // why it is asserted here rather than left to a comment.
        $timeout = (new GenerateAiQuestions(1))->timeout;

        expect(config('queue.connections.database.retry_after'))->toBeGreaterThan($timeout);
    });

    it('leaves nothing half-done when the whole batch fails', function () {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'no quota']], 429)]);

        $batch = aiBatch();
        (new GenerateAiQuestions($batch->id))->handle(app(App\Services\Ai\QuestionGenerator::class));

        // The page polls until the status settles - so a failure MUST land in a
        // terminal state, with the provider's own words kept.
        expect($batch->fresh())
            ->status->toBe(AiBatchStatus::Failed)
            ->drafts->toBe([])
            ->and($batch->fresh()->error)->toContain('no quota')
            ->and($batch->fresh()->status->isRunning())->toBeFalse();

        // And the model carries the reason, so the registry shows which key broke.
        expect($this->model->fresh()->last_error)->toContain('no quota');
    });

    it('turns the reply into paired drafts with token counts', function () {
        Http::fake(['api.anthropic.com/*' => Http::response(anthropicReply([bilingualMcq()]))]);

        $batch = aiBatch(['count' => 1]);
        (new GenerateAiQuestions($batch->id))->handle(app(App\Services\Ai\QuestionGenerator::class));

        $batch->refresh();

        expect($batch->status)->toBe(AiBatchStatus::Ready)
            ->and($batch->drafts)->toHaveCount(2)
            ->and($batch->prompt_tokens)->toBe(120)
            ->and($batch->completion_tokens)->toBe(350);

        [$ml, $en] = $batch->drafts;

        expect($ml['medium'])->toBe('ml')
            ->and($en['medium'])->toBe('en')
            ->and($ml['pair'])->toBe($en['pair'])
            ->and($ml['problem'])->toBeNull()
            ->and($ml['options'][0]['is_correct'])->toBeTrue()
            ->and($ml['options'][1]['is_correct'])->toBeFalse();

        expect($this->model->fresh()->last_used_at)->not->toBeNull();
    });

    it('survives a fenced reply and a missing language, keeping the bad draft visible', function () {
        $broken = bilingualMcq();
        unset($broken['en']);

        $fenced = "```json\n".json_encode(['questions' => [$broken]])."\n```";

        Http::fake(['api.anthropic.com/*' => Http::response([
            'content' => [['type' => 'text', 'text' => $fenced]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ])]);

        $batch = aiBatch(['count' => 1]);
        (new GenerateAiQuestions($batch->id))->handle(app(App\Services\Ai\QuestionGenerator::class));

        $drafts = $batch->refresh()->drafts;

        expect($drafts)->toHaveCount(2)
            ->and($drafts[0]['problem'])->toBeNull()
            ->and($drafts[1]['problem'])->toContain('missing the "en" version');
    });

    it('flags a question that already exists in the bank', function () {
        Question::factory()->create([
            'medium' => 'ml',
            'grade_id' => null,
            'subject_id' => $this->subject->id,
            'body' => 'കേരളത്തിന്റെ തലസ്ഥാനം ഏത്?',
        ]);

        Http::fake(['api.anthropic.com/*' => Http::response(anthropicReply([bilingualMcq()]))]);

        $batch = aiBatch(['count' => 1]);
        (new GenerateAiQuestions($batch->id))->handle(app(App\Services\Ai\QuestionGenerator::class));

        expect($batch->refresh()->drafts[0]['problem'])->toContain('Already in the bank');
    });

    it('lands the batch in failed, with the reason, when the provider refuses', function () {
        Http::fake(['api.anthropic.com/*' => Http::response(['error' => ['message' => 'invalid x-api-key']], 401)]);

        $batch = aiBatch();
        (new GenerateAiQuestions($batch->id))->handle(app(App\Services\Ai\QuestionGenerator::class));

        $batch->refresh();

        expect($batch->status)->toBe(AiBatchStatus::Failed)
            ->and($batch->error)->toContain('invalid x-api-key')
            ->and($this->model->fresh()->last_error)->toContain('invalid x-api-key');
    });
});

describe('the batch page', function () {
    it('shows the spinner while running and the review once ready', function () {
        Http::fake(['api.anthropic.com/*' => Http::response(anthropicReply([bilingualMcq()]))]);

        $batch = aiBatch(['count' => 1]);

        $this->actingAs($this->admin)->get(route('admin.ai.batches.show', $batch))
            ->assertOk()
            ->assertSee('Writing questions');

        expect($this->actingAs($this->admin)->get(route('admin.ai.batches.status', $batch))->json('status'))
            ->toBe('pending');

        (new GenerateAiQuestions($batch->id))->handle(app(App\Services\Ai\QuestionGenerator::class));

        $this->actingAs($this->admin)->get(route('admin.ai.batches.show', $batch))
            ->assertOk()
            ->assertSee('What is the capital of Kerala?')
            ->assertSee('കേരളത്തിന്റെ തലസ്ഥാനം ഏത്?');

        $this->actingAs($this->admin)->get(route('admin.ai.batches.index'))->assertOk();
    });
});

describe('confirming', function () {
    it('saves ticked drafts as DRAFT questions and links the language pair', function () {
        Http::fake(['api.anthropic.com/*' => Http::response(anthropicReply([bilingualMcq()]))]);

        $batch = aiBatch(['count' => 1]);
        (new GenerateAiQuestions($batch->id))->handle(app(App\Services\Ai\QuestionGenerator::class));
        $batch->refresh();

        $keys = array_column($batch->drafts, 'key');

        $this->actingAs($this->editor)
            ->post(route('admin.ai.batches.confirm', $batch), ['selected' => $keys])
            ->assertRedirect(route('admin.questions.index', ['status' => 'draft']));

        $questions = Question::query()->get();

        expect($questions)->toHaveCount(2)
            ->and($questions->pluck('status')->unique()->all())->toBe([ContentStatus::Draft])
            ->and($questions->pluck('medium.value')->sort()->values()->all())->toBe(['en', 'ml'])
            ->and($questions->pluck('translation_group_id')->unique())->toHaveCount(1)
            ->and($questions->first()->translation_group_id)->not->toBeNull()
            ->and($questions->first()->created_by)->toBe($this->editor->id);

        expect($batch->refresh())
            ->status->toBe(AiBatchStatus::Confirmed)
            ->confirmed_question_ids->toHaveCount(2);
    });

    it('applies the reviewer\'s edits before saving', function () {
        Http::fake(['api.anthropic.com/*' => Http::response(anthropicReply([bilingualMcq()]))]);

        $batch = aiBatch(['count' => 1, 'mediums' => ['en']]);
        (new GenerateAiQuestions($batch->id))->handle(app(App\Services\Ai\QuestionGenerator::class));
        $batch->refresh();

        $key = $batch->drafts[0]['key'];

        $this->actingAs($this->admin)->post(route('admin.ai.batches.confirm', $batch), [
            'selected' => [$key],
            'edits' => [$key => [
                'body' => 'Which city is the capital of Kerala?',
                'options' => [0 => 'Thiruvananthapuram (Trivandrum)'],
            ]],
        ]);

        $question = Question::query()->sole();

        expect($question->body)->toBe('Which city is the capital of Kerala?')
            ->and($question->options->firstWhere('is_correct', true)->body)
            ->toBe('Thiruvananthapuram (Trivandrum)');
    });

    it('saves nothing when an edit breaks a question', function () {
        Http::fake(['api.anthropic.com/*' => Http::response(anthropicReply([bilingualMcq()]))]);

        $batch = aiBatch(['count' => 1, 'mediums' => ['en']]);
        (new GenerateAiQuestions($batch->id))->handle(app(App\Services\Ai\QuestionGenerator::class));
        $batch->refresh();

        $key = $batch->drafts[0]['key'];

        $this->actingAs($this->admin)
            ->from(route('admin.ai.batches.show', $batch))
            ->post(route('admin.ai.batches.confirm', $batch), [
                'selected' => [$key],
                'edits' => [$key => ['body' => str_repeat('x', 2001)]],
            ])
            ->assertSessionHasErrors();

        expect(Question::query()->count())->toBe(0)
            ->and($batch->refresh()->status)->toBe(AiBatchStatus::Ready);
    });
});
