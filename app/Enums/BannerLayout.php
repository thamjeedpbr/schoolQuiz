<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a home-screen banner is drawn.
 *
 * `card` is the house layout and the default: the app paints the purple card in
 * its own palette and sets the words itself, so the text is translatable, wraps
 * at phone widths and can be read aloud. The picture is a cut-out beside it.
 *
 * `image` hands the whole card over to one uploaded picture. It exists because a
 * designed poster - a festival greeting, a sponsor's artwork - cannot be
 * reassembled from a tag, a heading and a button. It comes at a real cost, which
 * the admin form spells out: whatever the picture says is baked in, so it cannot
 * be translated, resized or read by a screen reader, and the banner's heading is
 * the only alt text there is.
 *
 * Two fixed choices, not a style field. The app still decides how each one is
 * drawn; nothing in the payload sets a colour, a size or a position.
 */
enum BannerLayout: string
{
    case Card = 'card';
    case Image = 'image';

    public function label(): string
    {
        return match ($this) {
            self::Card => 'House card (app draws it)',
            self::Image => 'Full image (one picture)',
        };
    }
}
