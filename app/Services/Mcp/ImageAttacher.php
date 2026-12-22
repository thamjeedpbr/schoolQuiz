<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Actions\SaveQuestionGroup;
use App\Http\Requests\Admin\StoreQuestionRequest;
use App\Models\Question;
use App\Models\QuestionGroup;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

/**
 * Puts a picture on a question or a question group - for the MCP photo tools
 * and the one-time upload page - through the panel's own rules: the question
 * form's `image` rule, and SaveQuestionGroup's `icon` / `photos` rules (type,
 * size, the 10-photo cap, read-and-answer only).
 */
final class ImageAttacher
{
    public function __construct(private readonly SaveQuestionGroup $groups) {}

    /** The question form's own rule for its picture. */
    public function checkQuestionImage(UploadedFile $image): void
    {
        $rule = (new StoreQuestionRequest)->rules()['image'];
        $validator = Validator::make(['image' => $image], ['image' => ['required', ...array_diff($rule, ['nullable'])]]);

        if ($validator->fails()) {
            throw new ToolError('The picture was refused.', ['errors' => $validator->errors()->toArray()]);
        }
    }

    /**
     * Sets the question's picture. The collection holds one file, so the old
     * picture is deleted once the new one is stored.
     */
    public function questionImage(Question $question, UploadedFile $image): void
    {
        $this->checkQuestionImage($image);

        $question->addMedia($image)->toMediaCollection(Question::IMAGE);
        $question->touch();
    }

    /**
     * Adds photos (and/or replaces the icon) on an existing group.
     *
     * @param  list<UploadedFile>  $photos
     */
    public function groupFiles(QuestionGroup $group, ?UploadedFile $icon, array $photos): void
    {
        if ($icon === null && $photos === []) {
            return;
        }

        // The group's own fields, so the type-dependent rules see what it is.
        $input = [...$group->only(['type', 'medium', 'name', 'order']), 'type' => $group->type->value, 'medium' => $group->medium->value];
        $files = array_filter(['icon' => $icon, 'photos' => $photos === [] ? null : $photos]);
        $request = Request::create('/', 'POST', $input, files: $files);

        $rules = array_intersect_key(SaveQuestionGroup::rules($request, $group), array_flip(['icon', 'photos', 'photos.*']));
        $validator = Validator::make([...$input, ...$files], $rules);

        if ($validator->fails()) {
            throw new ToolError('The picture was refused.', ['errors' => $validator->errors()->toArray()]);
        }

        $this->groups->storeFiles($group, $icon, $photos);
        $group->touch();
    }
}
