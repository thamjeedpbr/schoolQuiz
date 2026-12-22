<?php

declare(strict_types=1);

namespace App\Services\Uploads;

use App\Support\AppSettings;
use DOMDocument;
use DOMElement;
use DOMXPath;
use GdImage;
use Spatie\MediaLibrary\Support\File;
use Throwable;

/**
 * Makes an upload smaller before it is stored: photos and pictures are scaled
 * down and re-encoded, SVGs lose what only their editor needs.
 *
 * Never the reason an upload fails. Anything it cannot improve safely - an
 * animation, a CMYK print file, a picture too big for memory, a result that is
 * not really smaller - comes back as null and the original is stored untouched.
 */
final class UploadCompressor
{
    public function compress(string $path, bool $allowWebp = true): ?CompressedFile
    {
        try {
            $mime = File::getMimeType($path);

            return match (true) {
                ! self::enabledFor($mime) => null,
                $mime === 'image/svg+xml' => $this->svg($path),
                default => $this->picture($path, $allowWebp),
            };
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Whether the settings ask for this kind of file to be compressed. */
    public static function enabledFor(string $mime): bool
    {
        return match ($mime) {
            'image/jpeg', 'image/png', 'image/webp' => AppSettings::compressImages(),
            'image/svg+xml' => AppSettings::compressFiles(),
            default => false,
        };
    }

    private function picture(string $path, bool $allowWebp): ?CompressedFile
    {
        $size = (int) filesize($path);
        $info = getimagesize($path);

        if ($info === false
            || $size < (int) config('quiz.uploads.skip_below_kb') * 1024
            || ($info['channels'] ?? 3) === 4 // CMYK: GD would shift its colours
            || $this->isAnimated($path)) {
            return null;
        }

        [$width, $height, $type] = $info;
        $scale = min(1, AppSettings::imageMaxSide() / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        // Up to three copies are held at once: the source, one turned upright, the result.
        if (! $this->fitsInMemory(2 * $width * $height + $newWidth * $newHeight)) {
            return null;
        }

        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => @imagecreatefromwebp($path),
            default => false,
        };

        if ($image === false) {
            return null;
        }

        imagepalettetotruecolor($image);

        if ($scale < 1) {
            $image = $this->resize($image, $newWidth, $newHeight);
        }

        if ($type === IMAGETYPE_JPEG) {
            $image = $this->upright($image, $path);
        }

        imagealphablending($image, false);
        imagesavealpha($image, true);

        $webp = $allowWebp && AppSettings::imageFormat() === 'webp' && $type !== IMAGETYPE_WEBP;
        $quality = AppSettings::imageQuality();
        $target = $this->temporaryFile();

        $written = match (true) {
            $webp, $type === IMAGETYPE_WEBP => imagewebp($image, $target, $quality),
            $type === IMAGETYPE_JPEG => imageinterlace($image, true) && imagejpeg($image, $target, $quality),
            default => imagepng($image, $target, 9),
        };

        return $this->ifSmaller($written, $target, $size, $webp ? 'webp' : null);
    }

    /** Comments, editor metadata and indentation - nothing that is drawn. */
    private function svg(string $path): ?CompressedFile
    {
        $source = (string) file_get_contents($path);

        // A DOCTYPE can declare entities the drawing depends on.
        if (stripos($source, '<!DOCTYPE') !== false) {
            return null;
        }

        $svg = new DOMDocument;

        if (! @$svg->loadXML($source, LIBXML_NONET)) {
            return null;
        }

        $xpath = new DOMXPath($svg);
        $unused = $xpath->query('//comment() | //*[local-name()="metadata"]');
        $blank = $xpath->query('//text()[normalize-space()=""]');

        foreach ($unused ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        foreach ($blank ?: [] as $node) {
            $parent = $node->parentNode;

            // Between two words of a label, a space is part of the drawing.
            if ($parent instanceof DOMElement && in_array($parent->localName, ['svg', 'g', 'defs', 'symbol', 'clipPath', 'mask', 'linearGradient', 'radialGradient', 'pattern', 'marker', 'filter'], true)) {
                $parent->removeChild($node);
            }
        }

        $target = $this->temporaryFile();
        $written = file_put_contents($target, (string) $svg->saveXML()) !== false;

        return $this->ifSmaller($written, $target, strlen($source));
    }

    private function ifSmaller(bool $written, string $target, int $originalSize, ?string $extension = null): ?CompressedFile
    {
        $size = (int) filesize($target);

        // Re-encoding costs a little quality, so a few bytes are not worth it.
        if (! $written || $size === 0 || $size > $originalSize * 0.95) {
            @unlink($target);

            return null;
        }

        return new CompressedFile($target, $extension);
    }

    private function resize(GdImage $image, int $width, int $height): GdImage
    {
        $small = imagecreatetruecolor($width, $height);

        if ($small === false) {
            return $image;
        }

        // Copy transparency as it is instead of blending it onto black.
        imagealphablending($small, false);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $small;
    }

    /** Phones save photos sideways with a note saying which way is up; re-encoding drops the note. */
    private function upright(GdImage $image, string $path): GdImage
    {
        $orientation = function_exists('exif_read_data') ? (int) ((@exif_read_data($path) ?: [])['Orientation'] ?? 1) : 1;

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        // Counter-clockwise, after the flip above.
        $degrees = match ($orientation) {
            3 => 180,
            5, 8 => 90,
            6, 7 => 270,
            default => 0,
        };

        return $degrees === 0 ? $image : (imagerotate($image, $degrees, 0) ?: $image);
    }

    /** GD keeps only the first frame, or refuses the file. */
    private function isAnimated(string $path): bool
    {
        $head = (string) file_get_contents($path, length: 65536);

        return (str_starts_with($head, "\x89PNG") && str_contains($head, 'acTL'))
            || (str_starts_with($head, 'RIFF') && str_contains(substr($head, 0, 64), 'ANIM'));
    }

    private function fitsInMemory(int $pixels): bool
    {
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));

        return $limit <= 0 || $pixels * 5 < $limit - memory_get_usage(true);
    }

    private function temporaryFile(): string
    {
        return (string) tempnam(sys_get_temp_dir(), 'upload-');
    }
}
