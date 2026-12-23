<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Question;
use App\Models\QuestionGroup;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\PanelForm;
use App\Services\Mcp\ToolError;
use App\Services\Mcp\UploadLinks;

final class GetUploadLink extends Tool
{
    public function name(): string
    {
        return 'get_upload_link';
    }

    public function title(): string
    {
        return 'Get a link to upload a photo';
    }

    public function description(): string
    {
        return 'A private link (valid 30 minutes) where the user uploads pictures from their phone or computer straight to one question (question_image) or question group (group_photos, read-and-answer only, up to 10; group_icon, PNG/WebP), home banner (banner_image), subject (subject_icon), badge (badge_image) or reward (reward_image). Use it when the user wants to add a photo they have on their device - you cannot pass a chat attachment through yourself. Give the user the link and ask them to tell you when done; then get_question / get_question_group / list_banners / list_lookups / get_gamification shows the result. Claude Code can instead run: curl -F "files[]=@photo.jpg" "<link>".';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'target' => ['type' => 'string', 'enum' => UploadLinks::TARGETS],
            'id' => ['type' => 'integer', 'description' => 'The id of that question, group, banner, subject, badge or reward.'],
        ], ['target', 'id']);
    }

    public function writes(): bool
    {
        return true;
    }

    public function handle(array $args, McpContext $context): array
    {
        $target = (string) ($args['target'] ?? '');

        if (! in_array($target, UploadLinks::TARGETS, true)) {
            throw new ToolError('`target` must be one of: '.implode(', ', UploadLinks::TARGETS).'.');
        }

        $id = (int) ($args['id'] ?? 0);
        $subject = UploadLinks::subject($target, $id)
            ?? throw new ToolError(match ($target) {
                'question_image' => 'Question', 'banner_image' => 'Banner', 'subject_icon' => 'Subject', 'badge_image' => 'Badge', 'reward_image' => 'Reward', default => 'Question group'
            }." #{$id} does not exist.");

        match (true) {
            $subject instanceof Question => $context->authorize('update', $subject),
            $subject instanceof QuestionGroup => $context->authorize('create', Question::class),
            default => PanelForm::allows($context->user, $subject::class)
                || throw new ToolError('Your role does not allow this. Ask an administrator.'),
        };

        if ($target === 'group_photos' && $subject instanceof QuestionGroup && ! $subject->type->allowsPhotos()) {
            throw new ToolError('Only read-and-answer groups carry photos. Change its type first, or upload an icon instead.');
        }

        $context->summary = "{$target} link for #{$id}";

        return [
            'upload_url' => UploadLinks::make($target, $id, $context->user),
            'expires_in_minutes' => UploadLinks::minutes(),
            'for' => $target,
            'id' => $id,
        ];
    }
}
