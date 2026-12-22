<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Banner;
use App\Services\Mcp\ContentPresenter;
use App\Services\Mcp\McpContext;
use Illuminate\Database\Eloquent\Builder;

final class ListBanners extends Tool
{
    public function name(): string
    {
        return 'list_banners';
    }

    public function title(): string
    {
        return 'See the home banners';
    }

    public function description(): string
    {
        return 'The student home-screen banners, in the order they show, switched-off and expired ones included: words in both languages, link, layout, dates, picture and whether each is live now.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'exam_category_id' => ['type' => 'integer', 'description' => 'Only this exam category\'s banners.'],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $category = isset($args['exam_category_id']) ? (int) $args['exam_category_id'] : null;

        return [
            'banners' => Banner::query()->with('media')
                ->when($category !== null, fn (Builder $q) => $q->inExamCategory($category))
                ->ordered()->get()
                ->map(ContentPresenter::present(...))->all(),
        ];
    }
}
