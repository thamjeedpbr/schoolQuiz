<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Topic;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;

final class UpdateTopic extends SavePanelRecord
{
    public function name(): string
    {
        return 'update_topic';
    }

    public function title(): string
    {
        return 'Change a topic';
    }

    public function description(): string
    {
        return 'Changes a topic: its names, subject, class, parent, order, or whether it is active. Only the fields sent change. To add a topic use create_topic.';
    }

    protected function model(): string
    {
        return Topic::class;
    }

    protected function label(): string
    {
        return 'topic';
    }

    protected function words(): array
    {
        return ['name' => 150];
    }

    protected function fields(): array
    {
        return [
            'subject_id' => ['type' => 'integer', 'description' => 'A subject of the same exam category.'],
            'grade_id' => ['type' => ['integer', 'null'], 'description' => 'Null means any class.'],
            'parent_id' => ['type' => ['integer', 'null'], 'description' => 'Parent topic, for a sub-topic.'],
            'order' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Lower comes first.'],
            'is_active' => ['type' => 'boolean'],
        ];
    }

    public function inputSchema(): array
    {
        return [...parent::inputSchema(), 'required' => ['id']];
    }

    public function handle(array $args, McpContext $context): array
    {
        if (! isset($args['id'])) {
            throw new ToolError('`id` is required. To add a topic use create_topic.');
        }

        return parent::handle($args, $context);
    }
}
