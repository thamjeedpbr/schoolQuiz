<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Services\Mcp\GroupPresenter;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\ToolError;
use Illuminate\Support\Facades\DB;

final class CreateQuestionGroup extends SaveGroupTool
{
    public function name(): string
    {
        return 'create_question_group';
    }

    public function title(): string
    {
        return 'Create a question group';
    }

    public function description(): string
    {
        return 'Creates a question group (a themed quiz, a read-and-answer passage with photos, or a watch-and-answer video) and, in the same call, can write NEW questions straight into it (`questions`) and/or add existing ones (`question_ids`). New questions take the group\'s medium, class, subject and exam category unless they say otherwise, are shown ONLY inside this group unless a question sets is_general true (then it is also served in the general feed), and arrive as unverified drafts. All of them are validated first: if any is wrong, nothing is saved and the reply lists each failure by index. It starts INACTIVE unless is_active is true; students see it only when active and inside its dates. Photos: ChatGPT can pass attached images in `photos`/`icon`; otherwise give https links in `photo_urls`/`icon_url`, or create it first and use get_upload_link so the user uploads them. Confirm the details with the user first.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            ...GroupFields::properties(),
            'questions' => GroupQuestions::schema('New questions to write straight into this group, in order (after any question_ids). Same fields as create_questions; group fields are the defaults.'),
            'question_ids' => self::idList('Existing questions to put in the group, in order.'),
            ...GroupFields::pictureProperties(),
        ], ['type', 'medium', 'name']);
    }

    public function handle(array $args, McpContext $context): array
    {
        $this->refuseUnknown($args);

        $input = ['order' => 0, 'is_active' => false, 'is_featured' => false, ...$this->fields($args)];

        // Checked before anything is saved, so a wrong-medium question does not
        // leave a half-made group (and its uploaded photos) behind.
        $ids = is_array($args['question_ids'] ?? null) ? array_map('intval', $args['question_ids']) : [];
        $wrong = Question::query()->whereIn('id', $ids)->whereNotNull('medium')
            ->where('medium', '!=', (string) ($input['medium'] ?? ''))->pluck('id')->all();

        if ($wrong !== []) {
            throw new ToolError('These questions are not in the group\'s medium: #'.implode(', #', $wrong).'.');
        }

        // Every new question is checked before the group is saved, so one bad
        // question never leaves a group (or half its questions) behind.
        $context->authorize('create', Question::class);
        $new = GroupQuestions::check($args['questions'] ?? null, $input, $context, $this);

        [$group, $newIds] = DB::transaction(function () use ($input, $args, $context, $ids, $new): array {
            $group = $this->persist($input, $args, $context, null);

            if ($ids !== []) {
                (new AddQuestionsToGroup)->handle(['group_id' => $group->id, 'ids' => $ids], $context);
            }

            return [$group, GroupQuestions::save($group, $new, $context)];
        });

        $group->load('questions.grade', 'questions.subject');

        $context->summary = "group #{$group->id} created"
            .($newIds === [] ? '' : ' with new question(s) #'.implode(', #', $newIds));

        return [
            ...GroupPresenter::full($group),
            'new_questions' => GroupQuestions::presented($newIds),
            'note' => $newIds === [] ? null : 'New questions are unverified drafts. Verify them (verify_questions) and publish them (set_question_status) when a person has checked them.',
        ];
    }
}
