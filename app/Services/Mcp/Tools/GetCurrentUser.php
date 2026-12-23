<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Banner;
use App\Models\Level;
use App\Models\Question;
use App\Models\Subject;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\PanelForm;

final class GetCurrentUser extends Tool
{
    public function name(): string
    {
        return 'get_current_user';
    }

    public function title(): string
    {
        return 'Who am I connected as';
    }

    public function description(): string
    {
        return 'The admin-panel user this assistant acts as: name, roles, whether this connection may make changes, and what the role allows (questions, publishing, subjects, banners, levels…). Call it first if unsure what you can do.';
    }

    public function inputSchema(): array
    {
        return self::schema([]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $user = $context->user;
        $probe = new Question;

        return [
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->getRoleNames()->values()->all(),
            'connection' => [
                'name' => $context->connection->name,
                'access' => $context->connection->access,
                'can_make_changes' => $context->connection->canWrite(),
            ],
            'allowed' => [
                'create_and_edit_questions' => $user->can('create', Question::class),
                'verify_questions' => $user->can('verify', $probe),
                'publish_and_unpublish' => $user->can('publish', $probe),
                'archive' => $user->can('delete', $probe),
                'manage_classes_subjects_topics' => PanelForm::allows($user, Subject::class),
                'manage_exam_categories_and_banners' => PanelForm::allows($user, Banner::class),
                'manage_levels_badges_rewards' => PanelForm::allows($user, Level::class),
                'manage_gamification_settings' => $user->can('manage-settings'),
            ],
            'today' => now()->toDateString(),
            'timezone' => config('app.timezone'),
            'panel_url' => route('admin.dashboard'),
        ];
    }
}
