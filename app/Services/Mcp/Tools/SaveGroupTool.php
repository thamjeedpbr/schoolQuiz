<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Actions\SaveQuestionGroup;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\Mcp\GroupPresenter;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

/**
 * Shared by create_question_group and update_question_group: validates with
 * SaveQuestionGroup::rules() - files included - and saves through it, exactly
 * as the panel's group form does.
 */
abstract class SaveGroupTool extends Tool
{
    public function __construct(protected readonly SaveQuestionGroup $save) {}

    public function writes(): bool
    {
        return true;
    }

    public function fileParams(): array
    {
        return ['photos', 'icon'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $args
     * @param  list<int>  $removing  photos that go once the new ones are in
     */
    protected function persist(array $input, array $args, McpContext $context, ?QuestionGroup $group, array $removing = []): QuestionGroup
    {
        $context->authorize('create', Question::class);

        $photos = $this->images($args, 'photos', 'photo_urls');
        $icons = $this->images($args, 'icon', 'icon_url');

        if (count($icons) > 1) {
            throw new ToolError('Send one icon.');
        }

        $icon = $icons[0] ?? null;
        $files = array_filter(['icon' => $icon, 'photos' => $photos === [] ? null : $photos]);

        $request = Request::create('/', 'POST', $input, files: $files);
        $validator = Validator::make([...$input, ...$files], SaveQuestionGroup::rules($request, $group, count($removing)));

        if ($validator->fails()) {
            throw new ToolError('Validation failed. Fix these fields and try again.', ['errors' => $validator->errors()->toArray()]);
        }

        /** @var array<string, mixed> $data */
        $data = $validator->validated();
        /** @var list<UploadedFile> $photos */
        $group = $group === null
            ? $this->save->create($data, $context->user->id, $icon, $photos)
            : $this->save->update($group, $data, $icon, $photos);

        return $group->fresh(GroupPresenter::RELATIONS) ?? $group;
    }

    /**
     * Tool arguments restricted to the group's fields.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    protected function fields(array $args): array
    {
        return array_intersect_key($args, array_flip(GroupFields::COLUMNS));
    }
}
