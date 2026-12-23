<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Http\Requests\Admin\StoreQuestionRequest;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Services\Mcp\ImageAttacher;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\RemoteImage;
use App\Services\Mcp\ToolError;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route;

/**
 * One thing an AI assistant can do in the admin panel.
 *
 * A tool is a thin adapter, like a controller: it validates with the panel's own
 * FormRequest, checks the panel's own policy and calls the panel's own Action.
 * Nothing here may decide something the panel decides differently.
 */
abstract class Tool
{
    abstract public function name(): string;

    abstract public function title(): string;

    abstract public function description(): string;

    /** @return array<string, mixed> JSON Schema for the arguments. */
    abstract public function inputSchema(): array;

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    abstract public function handle(array $args, McpContext $context): array;

    /** Changes data. Hidden from a read-only connection, and refused if called anyway. */
    public function writes(): bool
    {
        return false;
    }

    /** Takes something away (archiving, unpublishing). Clients ask before running it. */
    public function destructive(): bool
    {
        return false;
    }

    /**
     * Arguments that take a file the user attached in ChatGPT. ChatGPT then
     * sends {download_url, file_id, …} for them (Apps SDK `openai/fileParams`);
     * other clients ignore it and use the matching `*_url` argument.
     *
     * @return list<string>
     */
    public function fileParams(): array
    {
        return [];
    }

    /** @return array<string, mixed> The MCP tools/list entry. */
    public function definition(): array
    {
        $meta = $this->fileParams() === [] ? [] : ['_meta' => ['openai/fileParams' => $this->fileParams()]];

        return $meta + [
            'name' => $this->name(),
            'title' => $this->title(),
            'description' => $this->description(),
            'inputSchema' => $this->inputSchema(),
            'annotations' => [
                'title' => $this->title(),
                'readOnlyHint' => ! $this->writes(),
                'destructiveHint' => $this->destructive(),
                'idempotentHint' => ! $this->writes(),
                'openWorldHint' => false,
            ],
        ];
    }

    /**
     * Runs a panel FormRequest over tool arguments, exactly as a form post
     * would be: the same sanitising, the same rules, the same messages.
     *
     * @param  class-string<FormRequest>  $requestClass
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    protected function validateWith(string $requestClass, array $input, McpContext $context, ?Question $question = null): array
    {
        $base = Request::create('/mcp', 'POST', $input, server: ['HTTP_ACCEPT' => 'application/json']);

        $form = $requestClass::createFrom($base);
        $form->setContainer(app())->setRedirector(app('redirect'));
        $form->setUserResolver(fn () => $context->user);

        // UpdateQuestionRequest reads the question being edited from the route.
        $route = new Route(['POST'], 'mcp', []);
        $route->parameters = $question !== null ? ['question' => $question] : [];
        $form->setRouteResolver(fn () => $route);

        try {
            $form->validateResolved();
        } catch (HttpResponseException $e) {
            $body = json_decode((string) $e->getResponse()->getContent(), true);

            throw new ToolError(
                'Validation failed. Fix these fields and try again.',
                ['errors' => is_array($body) ? ($body['errors'] ?? []) : []],
            );
        }

        /** @var array<string, mixed> */
        return $form->validated();
    }

    /**
     * A new question's input, validated as the panel's form validates it.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateQuestion(array $input, McpContext $context): array
    {
        return $this->validateWith(StoreQuestionRequest::class, $input, $context);
    }

    /**
     * The picture a new question names in `image_url`, downloaded and checked by
     * the question form's own rule, before anything is saved.
     *
     * @param  array<string, mixed>  $item
     */
    public function newQuestionPicture(array $item): ?UploadedFile
    {
        $url = $item['image_url'] ?? null;

        if ($url === null || $url === '') {
            return null;
        }

        $picture = app(RemoteImage::class)->fetch($url, 'image_url');
        app(ImageAttacher::class)->checkQuestionImage($picture);

        return $picture;
    }

    /** @param  array<string, mixed>  $args */
    protected function question(array $args, string $key = 'id'): Question
    {
        $id = $args[$key] ?? null;

        if (! is_numeric($id)) {
            throw new ToolError("`{$key}` must be a question id.");
        }

        return Question::query()->find((int) $id)
            ?? throw new ToolError("Question #{$id} does not exist.");
    }

    /**
     * @param  array<string, mixed>  $args
     * @return list<int>
     */
    protected function ids(array $args, string $key = 'ids', int $max = 200): array
    {
        $ids = $args[$key] ?? null;

        if (! is_array($ids) || $ids === []) {
            throw new ToolError("`{$key}` must be a non-empty list of question ids.");
        }

        if (count($ids) > $max) {
            throw new ToolError("At most {$max} ids per call.");
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * A misspelt field is refused, not ignored: the assistant would otherwise
     * report a change that never happened, or read the wrong thing.
     *
     * @param  array<string, mixed>  $args
     */
    protected function refuseUnknown(array $args): void
    {
        $unknown = array_diff(array_keys($args), array_keys((array) $this->inputSchema()['properties']));

        if ($unknown !== []) {
            throw new ToolError('Unknown field(s): '.implode(', ', $unknown).'.');
        }
    }

    /**
     * The exam category a call names, or the default one when it names none.
     *
     * @param  array<string, mixed>  $args
     */
    protected function examCategoryId(array $args): ?int
    {
        $asked = $args['exam_category_id'] ?? null;

        if ($asked !== null && (! is_numeric($asked) || ! ExamCategory::query()->whereKey((int) $asked)->exists())) {
            throw new ToolError('That exam category does not exist. See list_lookups.');
        }

        return $asked === null ? ExamCategory::defaultId() : (int) $asked;
    }

    /** @return array<string, mixed> A ChatGPT attached file (Apps SDK file param). */
    protected static function chatFile(string $description): array
    {
        return [
            'type' => 'object',
            'description' => $description,
            'properties' => [
                'download_url' => ['type' => 'string'],
                'file_id' => ['type' => 'string'],
                'mime_type' => ['type' => 'string'],
                'file_name' => ['type' => 'string'],
            ],
            'required' => ['download_url', 'file_id'],
        ];
    }

    /**
     * Pictures from a ChatGPT file argument and/or an https-link argument.
     *
     * @param  array<string, mixed>  $args
     * @return list<UploadedFile>
     */
    protected function images(array $args, string $fileKey, string $urlKey): array
    {
        $items = [];

        foreach ([$fileKey, $urlKey] as $key) {
            $value = $args[$key] ?? null;

            if ($value === null || $value === [] || $value === '') {
                continue;
            }

            // One file object / URL, or a list of them.
            $list = is_array($value) && array_is_list($value) ? $value : [$value];

            foreach ($list as $i => $item) {
                $items[] = app(RemoteImage::class)->fetch($item, count($list) > 1 ? "{$key}[{$i}]" : $key);
            }
        }

        return $items;
    }

    /** @return array<string, mixed> */
    protected static function idList(string $description, int $max = 200): array
    {
        return ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => $max, 'description' => $description];
    }

    /**
     * @param  array<string, mixed>  $properties
     * @param  list<string>  $required
     * @return array<string, mixed>
     */
    protected static function schema(array $properties, array $required = []): array
    {
        $schema = ['type' => 'object', 'properties' => $properties === [] ? (object) [] : $properties, 'additionalProperties' => false];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }
}
