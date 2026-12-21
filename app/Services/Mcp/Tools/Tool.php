<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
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

    /** @return array<string, mixed> The MCP tools/list entry. */
    public function definition(): array
    {
        return [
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
