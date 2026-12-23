<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\BannerAnimation;
use App\Models\Banner;
use App\Support\BannerLink;
use Carbon\CarbonImmutable;

final class SaveBanner extends SavePanelRecord
{
    public function name(): string
    {
        return 'save_banner';
    }

    public function title(): string
    {
        return 'Add or change a home banner';
    }

    public function description(): string
    {
        return 'Adds a banner to the student home screen of one exam category, or changes one when `id` is given (only the fields sent). A new one needs a title and starts switched OFF unless is_active is true. layout "card": the app draws the card in its own colours with the words, and the picture is a cut-out beside them. layout "image": the picture is the whole banner, so it needs one, and the title is its alt text. Colours and styling cannot be set. Picture: `image` (ChatGPT attachment) or `image_url`, or save a card first and use get_upload_link with target banner_image. The picture may itself move: an animated WebP or animated PNG (up to 4 MB as a full image, 2 MB on a card) is stored as it is and plays in the app and on the website; GIF and video are refused.';
    }

    protected function model(): string
    {
        return Banner::class;
    }

    protected function label(): string
    {
        return 'banner';
    }

    protected function words(): array
    {
        return ['title' => 120, 'tag' => 40, 'subtitle' => 200, 'cta_label' => 30];
    }

    protected function fields(): array
    {
        return [
            'link_to' => ['type' => ['string', 'null'], 'enum' => [...BannerLink::keys(), BannerLink::CUSTOM, null], 'description' => 'The screen a tap opens. question_group also needs question_group_id; custom needs link_url. Null: the banner cannot be tapped.'],
            'question_group_id' => ['type' => ['integer', 'null'], 'description' => 'With link_to question_group: which one. Live, with questions, and in the banner\'s exam category.'],
            'link_url' => ['type' => ['string', 'null'], 'maxLength' => 500, 'description' => 'Only for somewhere link_to does not list: a full https link, or a path in the app (/app/play?subject_id=3). Ignored when link_to names a screen.'],
            'layout' => ['type' => 'string', 'enum' => ['card', 'image']],
            'tap_animation' => ['type' => ['string', 'null'], 'enum' => [...array_column(BannerAnimation::cases(), 'value'), null], 'description' => 'An animation the app plays over the screen when a child taps, while the link opens. Null: none.'],
            'order' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Lower comes first.'],
            'is_active' => ['type' => 'boolean'],
            'starts_at' => ['type' => ['string', 'null'], 'description' => 'India time, YYYY-MM-DD HH:MM. Null: at once.'],
            'ends_at' => ['type' => ['string', 'null'], 'description' => 'India time, YYYY-MM-DD HH:MM. Null: until switched off.'],
        ];
    }

    protected function defaults(): array
    {
        return ['layout' => 'card', 'order' => 0, 'is_active' => false];
    }

    protected function picture(): array
    {
        return ['field' => 'image', 'argument' => 'image', 'collection' => Banner::IMAGE];
    }

    protected function prepare(array $input): array
    {
        // A time sent with an offset ("…Z") is turned into India time; the column
        // stores the clock as written. Anything unreadable is left for the rules.
        foreach (['starts_at', 'ends_at'] as $field) {
            $value = $input[$field] ?? null;

            if (is_string($value) && strtotime($value) !== false) {
                $zone = (string) config('app.timezone');
                $input[$field] = CarbonImmutable::parse($value, $zone)->setTimezone($zone)->format('Y-m-d H:i:s');
            }
        }

        return $input;
    }
}
