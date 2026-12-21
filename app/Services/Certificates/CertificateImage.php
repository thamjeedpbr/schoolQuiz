<?php

declare(strict_types=1);

namespace App\Services\Certificates;

use App\Models\Student;
use App\Support\TopperTitleText;
use Carbon\CarbonImmutable;
use GdImage;
use RuntimeException;

/**
 * The ranking certificate as a PNG, drawn on the server - for WhatsApp, where
 * there is no browser to draw it.
 *
 * A copy of the website's certificate (schoolQuiz-Frontend
 * app/composables/useCertificate.ts): the same 1080x1350 layout, colours, words,
 * fonts and pictures, so a certificate from WhatsApp and one from the app are the
 * same certificate. A change to one is a change to both.
 *
 * Drawn at twice the size and scaled down, because GD does not smooth the edges
 * of filled shapes. The fonts (resources/certificate, OFL) are variable fonts
 * GD can only draw at their default weight, so heavier weights are drawn by
 * stamping the text a few times around a small circle.
 */
final class CertificateImage
{
    private const W = 1080;

    private const H = 1350;

    /** Drawing scale: shapes are drawn at 2x and the result is scaled down. */
    private const S = 2;

    /** The app's palette (the violet; the public site's logo purple is not the app's). */
    private const COLOURS = [
        'white' => '#ffffff',
        'brand-50' => '#f5f1ff', 'brand-100' => '#ede7fe', 'brand-200' => '#ddd1fc', 'brand-300' => '#c4aef9',
        'brand-400' => '#a585f5', 'brand-500' => '#8b5cf6', 'brand-600' => '#7c4dee', 'brand-700' => '#6a3ad8',
        'brand-800' => '#562cb0',
        'pink-300' => '#ff8bbd', 'pink-400' => '#ff5ea6', 'pink-500' => '#ff3d9a',
        'accent-300' => '#ffdb8e', 'accent-400' => '#ffc857', 'accent-500' => '#ffb02e',
        'ink-500' => '#6b7280',
    ];

    private GdImage $im;

    /**
     * A student's certificate for one title, issued today - what the website
     * draws for them, as a PNG.
     *
     * @param  array{scope: string, scope_id: int, place: string|null, period: string, period_key: string, rank: int, points: int, out_of: int, as_of: string|null}  $title
     */
    public function forStudent(Student $student, array $title): string
    {
        return $this->png(
            $title,
            (string) $student->name,
            $student->schoolLabel(),
            $student->gender,
            $student->examCategory?->code,
            now()->toImmutable(),
        );
    }

    /**
     * @param  array{scope: string, place: string|null, period: string, rank: int, points: int, out_of: int}  $title
     */
    public function png(array $title, string $name, ?string $school, ?string $gender, ?string $exam, CarbonImmutable $issuedOn): string
    {
        $big = imagecreatetruecolor(self::W * self::S, self::H * self::S);

        if ($big === false) {
            throw new RuntimeException('Could not create the certificate image.');
        }

        $this->im = $big;
        imagealphablending($this->im, true);
        imagesavealpha($this->im, true);

        $this->draw($title, $name, $school, $gender, $exam, $issuedOn);

        $out = imagecreatetruecolor(self::W, self::H);

        if ($out === false) {
            throw new RuntimeException('Could not create the certificate image.');
        }

        imagecopyresampled($out, $this->im, 0, 0, 0, 0, self::W, self::H, self::W * self::S, self::H * self::S);

        ob_start();
        imagepng($out, null, 6);

        return (string) ob_get_clean();
    }

    /** @param  array{scope: string, place: string|null, period: string, rank: int, points: int, out_of: int}  $title */
    private function draw(array $title, string $name, ?string $school, ?string $gender, ?string $exam, CarbonImmutable $issuedOn): void
    {
        $W = self::W;

        // The field: flat brand purple.
        imagefilledrectangle($this->im, 0, 0, $W * self::S, self::H * self::S, $this->c('brand-600'));
        $this->confetti();

        // The paper, and its stitched edge.
        $card = ['x' => 64, 'y' => 160, 'w' => $W - 128, 'h' => 990, 'r' => 56];
        $this->roundRect($card['x'], $card['y'], $card['w'], $card['h'], $card['r'], 'white');
        $this->stitches($card['x'] + 22, $card['y'] + 22, $card['w'] - 44, $card['h'] - 44, $card['r'] - 18, 'brand-200');

        // Mascot on the card's bottom edge, logo bottom left.
        $mascot = $this->picture($gender === 'female' ? 'mascot-girl.png' : 'mascot-boy.png');
        if ($mascot !== null) {
            $mh = 300;
            $mw = (int) round(imagesx($mascot) / imagesy($mascot) * $mh);
            $this->place($mascot, $card['x'] + $card['w'] - $mw - 30, $card['y'] + $card['h'] - $mh - 2, $mw, $mh);
        }

        $logo = $this->picture('logo.png');
        if ($logo !== null) {
            $lh = 92;
            $lw = (int) round(imagesx($logo) / imagesy($logo) * $lh);
            $this->place($logo, $card['x'] + 70, $card['y'] + $card['h'] - $lh - 64, $lw, $lh);
        }

        $this->rosette($W / 2, $card['y'] + 60, $title['rank']);

        // The words.
        $this->text('Well done,', $W / 2, 500, 34, 'manrope', 600, 'ink-500');

        $nameSize = $this->fit($name, 800, 104, 56, 'baloo');
        $nameBase = 500 + 18 + $nameSize * 0.9;
        $nameWidth = min($this->width($name, $nameSize, 'baloo'), 820);
        $this->text($name, $W / 2, $nameBase, $nameSize, 'baloo', 800, 'brand-700');

        // The yellow brush-stroke under the name.
        $this->curve(
            [$W / 2 - $nameWidth / 2 + 10, $nameBase + 26],
            [$W / 2, $nameBase + 6],
            [$W / 2 + $nameWidth / 2 - 10, $nameBase + 22],
            14,
            'accent-400',
        );

        $y = $nameBase + 120;
        foreach (array_slice($this->wrap(TopperTitleText::text($title), 820, 54, 'baloo'), 0, 2) as $line) {
            $this->text($line, $W / 2, $y, 54, 'baloo', 700, 'brand-600');
            $y += 62;
        }

        $this->text(self::standing($title), $W / 2, $y + 6, 30, 'manrope', 600, 'ink-500');
        $y += 50;

        if (filled($school) && $title['scope'] !== 'school') {
            $this->text($this->clip((string) $school, 820, 30, 'manrope'), $W / 2, $y + 6, 30, 'manrope', 600, 'ink-500');
            $y += 46;
        }

        // The date, in a lavender pill.
        $date = $issuedOn->setTimezone('Asia/Kolkata')->format('j F Y');
        $dw = $this->width($date, 28, 'manrope') + 64;
        $this->roundRect($W / 2 - $dw / 2, $y + 12, $dw, 56, 28, 'brand-50');
        $this->text($date, $W / 2, $y + 50, 28, 'manrope', 700, 'brand-800');

        // Under the card, on the purple: the invitation.
        $boast = $title['rank'] === 1
            ? "I'm a topper on Hywill!"
            : ($title['rank'] <= 10 ? "I'm in the top 10 on Hywill!" : "I'm on the Hywill leaderboard!");
        $this->text($boast, $W / 2, 1228, 44, 'baloo', 800, 'white');

        $site = preg_replace('#^https?://|/$#', '', (string) config('quiz.whatsapp_assistant.site_url'));
        $this->text($this->clip('Practise for '.($exam ?? 'LSS & USS').' with me at '.$site, $W - 120, 30, 'manrope'), $W / 2, 1282, 30, 'manrope', 600, 'brand-100');
    }

    /**
     * "First of 120 children, with 4,560 points".
     *
     * @param  array{rank: int, points: int, out_of: int}  $title
     */
    public static function standing(array $title): string
    {
        $place = $title['rank'] === 1 ? 'First' : TopperTitleText::ordinal($title['rank']);

        return "{$place} of {$title['out_of']} children, with ".self::indian($title['points']).' points';
    }

    /** 123456 -> "1,23,456", as en-IN groups digits. */
    private static function indian(int $n): string
    {
        $s = (string) abs($n);

        if (strlen($s) > 3) {
            $s = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', substr($s, 0, -3)).','.substr($s, -3);
        }

        return ($n < 0 ? '-' : '').$s;
    }

    private function rosette(float $cx, float $cy, int $rank): void
    {
        // Ribbon tails, behind the medal.
        foreach ([[-46, 'pink-500'], [46, 'brand-500']] as [$dx, $colour]) {
            $this->polygon([
                [$cx + $dx - 44, $cy + 40], [$cx + $dx + 44, $cy + 40],
                [$cx + $dx * 1.9 + 40, $cy + 200], [$cx + $dx * 1.9, $cy + 172], [$cx + $dx * 1.9 - 40, $cy + 200],
            ], $colour);
        }

        // Scalloped edge.
        $points = [];
        for ($i = 0; $i < 44; $i++) {
            $a = M_PI * $i / 22 - M_PI / 2;
            $r = $i % 2 === 0 ? 128 : 112;
            $points[] = [$cx + cos($a) * $r, $cy + sin($a) * $r];
        }
        $this->polygon($points, 'accent-500');
        $this->circle($cx, $cy, 98, 'accent-400');

        for ($i = 0; $i < 52; $i++) {
            $a = 2 * M_PI * $i / 52;
            $this->circle($cx + cos($a) * 84, $cy + sin($a) * 84, 2.5, 'accent-300');
        }

        // The place: a big number and a small raised suffix, centred together.
        $number = (string) $rank;
        $suffix = substr(TopperTitleText::ordinal($rank), strlen($number));
        $size = strlen($number) > 2 ? 76 : (strlen($number) > 1 ? 104 : 136);
        $nw = $this->width($number, $size, 'baloo');
        $sw = $this->width($suffix, 40, 'baloo');
        $x = $cx - ($nw + $sw + 4) / 2;
        $this->text($number, $x, $cy + $size * 0.35, $size, 'baloo', 800, 'brand-800', 'left');
        $this->text($suffix, $x + $nw + 4, $cy - $size * 0.05, 40, 'baloo', 800, 'brand-800', 'left');
    }

    /** Stars, dots and diamonds on the purple. */
    private function confetti(): void
    {
        foreach ([[140, 80, 26, 'accent-400'], [930, 96, 20, 'accent-300'], [1010, 1200, 18, 'accent-400'], [70, 1290, 14, 'accent-300']] as [$x, $y, $r, $c]) {
            $points = [];
            for ($i = 0; $i < 10; $i++) {
                $a = M_PI * $i / 5 - M_PI / 2;
                $rr = $i % 2 === 0 ? $r : $r * 0.45;
                $points[] = [$x + cos($a) * $rr, $y + sin($a) * $rr];
            }
            $this->polygon($points, $c);
        }

        foreach ([[300, 60, 8, 'pink-300'], [780, 52, 6, 'brand-300'], [40, 640, 7, 'pink-300'], [1045, 520, 9, 'brand-300'], [200, 1320, 6, 'pink-300'], [880, 1318, 7, 'brand-300']] as [$x, $y, $r, $c]) {
            $this->circle($x, $y, $r, $c);
        }

        foreach ([[60, 220, 16, 'brand-400'], [1020, 300, 14, 'pink-400'], [980, 1290, 12, 'brand-400']] as [$x, $y, $s, $c]) {
            $h = $s * 0.72;
            $this->polygon([[$x, $y - $h], [$x + $h, $y], [$x, $y + $h], [$x - $h, $y]], $c);
        }
    }

    // -- Drawing, in certificate pixels (scaled here) ----------------------------

    private function text(string $text, float $x, float $baseline, float $px, string $font, int $weight, string $colour, string $align = 'center'): void
    {
        $size = $px * self::S * 0.75;
        $width = $this->width($text, $px, $font) * self::S;
        $left = $align === 'center' ? $x * self::S - $width / 2 : $x * self::S;
        $top = $baseline * self::S;
        $file = $this->font($font);
        $colour = $this->c($colour);

        // The default instances are Baloo 2 Regular and Manrope ExtraLight: stamp
        // around a circle to reach the weight the website uses.
        $base = $font === 'baloo' ? 400 : 200;
        $radius = max(0, ($weight - $base) / 100) * $px * self::S * ($font === 'baloo' ? 0.0075 : 0.0045);
        $steps = $radius > 0 ? 16 : 0;

        for ($i = 0; $i < $steps; $i++) {
            $a = 2 * M_PI * $i / $steps;
            imagettftext($this->im, $size, 0, (int) round($left + cos($a) * $radius), (int) round($top + sin($a) * $radius), $colour, $file, $text);
        }

        imagettftext($this->im, $size, 0, (int) round($left), (int) round($top), $colour, $file, $text);
    }

    /** Width in certificate pixels, with the stamping included. */
    private function width(string $text, float $px, string $font): float
    {
        $box = imagettfbbox($px * 0.75 * 4, 0, $this->font($font), $text);

        return $box === false ? 0.0 : (abs($box[2] - $box[0]) / 4) * 1.03;
    }

    /** The largest size from $max down to $min at which $text fits. */
    private function fit(string $text, float $width, int $max, int $min, string $font): int
    {
        for ($size = $max; $size > $min; $size -= 4) {
            if ($this->width($text, $size, $font) <= $width) {
                return $size;
            }
        }

        return $min;
    }

    /** @return list<string> */
    private function wrap(string $text, float $width, float $px, string $font): array
    {
        $lines = [];
        $line = '';

        foreach (explode(' ', $text) as $word) {
            $next = $line === '' ? $word : "{$line} {$word}";

            if ($line !== '' && $this->width($next, $px, $font) > $width) {
                $lines[] = $line;
                $line = $word;
            } else {
                $line = $next;
            }
        }

        if ($line !== '') {
            $lines[] = $line;
        }

        return $lines;
    }

    /** Cut to fit, with an ellipsis. */
    private function clip(string $text, float $width, float $px, string $font): string
    {
        if ($this->width($text, $px, $font) <= $width) {
            return $text;
        }

        while (mb_strlen($text) > 1 && $this->width($text.'…', $px, $font) > $width) {
            $text = mb_substr($text, 0, -1);
        }

        return rtrim($text).'…';
    }

    private function roundRect(float $x, float $y, float $w, float $h, float $r, string $colour): void
    {
        [$x, $y, $w, $h, $r] = array_map(fn (float $v): int => (int) round($v * self::S), [$x, $y, $w, $h, $r]);
        $c = $this->c($colour);

        imagefilledrectangle($this->im, $x + $r, $y, $x + $w - $r, $y + $h, $c);
        imagefilledrectangle($this->im, $x, $y + $r, $x + $w, $y + $h - $r, $c);

        foreach ([[$x + $r, $y + $r], [$x + $w - $r, $y + $r], [$x + $r, $y + $h - $r], [$x + $w - $r, $y + $h - $r]] as [$cx, $cy]) {
            imagefilledellipse($this->im, $cx, $cy, $r * 2, $r * 2, $c);
        }
    }

    /** Round dots every 16px along a rounded rectangle - a sewn edge. */
    private function stitches(float $x, float $y, float $w, float $h, float $r, string $colour): void
    {
        $gap = 16;
        $edges = [
            [[$x + $r, $y], [$x + $w - $r, $y]],
            [[$x + $w, $y + $r], [$x + $w, $y + $h - $r]],
            [[$x + $w - $r, $y + $h], [$x + $r, $y + $h]],
            [[$x, $y + $h - $r], [$x, $y + $r]],
        ];

        foreach ($edges as [[$x1, $y1], [$x2, $y2]]) {
            $length = hypot($x2 - $x1, $y2 - $y1);
            for ($d = 0; $d <= $length; $d += $gap) {
                $this->circle($x1 + ($x2 - $x1) * $d / $length, $y1 + ($y2 - $y1) * $d / $length, 2.5, $colour);
            }
        }

        foreach ([[$x + $w - $r, $y + $r, -90], [$x + $w - $r, $y + $h - $r, 0], [$x + $r, $y + $h - $r, 90], [$x + $r, $y + $r, 180]] as [$cx, $cy, $start]) {
            $steps = max(1, (int) floor((M_PI / 2 * $r) / $gap));
            for ($i = 1; $i < $steps; $i++) {
                $a = deg2rad($start + 90 * $i / $steps);
                $this->circle($cx + cos($a) * $r, $cy + sin($a) * $r, 2.5, $colour);
            }
        }
    }

    /**
     * A thick quadratic curve with round ends.
     *
     * @param  array{0: float, 1: float}  $p0
     * @param  array{0: float, 1: float}  $p1
     * @param  array{0: float, 1: float}  $p2
     */
    private function curve(array $p0, array $p1, array $p2, float $thickness, string $colour): void
    {
        for ($i = 0; $i <= 200; $i++) {
            $t = $i / 200;
            $x = (1 - $t) ** 2 * $p0[0] + 2 * (1 - $t) * $t * $p1[0] + $t ** 2 * $p2[0];
            $y = (1 - $t) ** 2 * $p0[1] + 2 * (1 - $t) * $t * $p1[1] + $t ** 2 * $p2[1];
            $this->circle($x, $y, $thickness / 2, $colour);
        }
    }

    private function circle(float $x, float $y, float $r, string $colour): void
    {
        $d = (int) round($r * 2 * self::S);
        imagefilledellipse($this->im, (int) round($x * self::S), (int) round($y * self::S), $d, $d, $this->c($colour));
    }

    /** @param  list<array{0: float|int, 1: float|int}>  $points */
    private function polygon(array $points, string $colour): void
    {
        $flat = [];
        foreach ($points as [$px, $py]) {
            $flat[] = (int) round($px * self::S);
            $flat[] = (int) round($py * self::S);
        }

        imagefilledpolygon($this->im, $flat, $this->c($colour));
    }

    private function place(GdImage $picture, float $x, float $y, float $w, float $h): void
    {
        imagecopyresampled(
            $this->im, $picture,
            (int) round($x * self::S), (int) round($y * self::S), 0, 0,
            (int) round($w * self::S), (int) round($h * self::S), imagesx($picture), imagesy($picture),
        );
    }

    private function picture(string $file): ?GdImage
    {
        $image = @imagecreatefrompng(resource_path('certificate/'.$file));

        return $image === false ? null : $image;
    }

    private function font(string $font): string
    {
        return resource_path('certificate/'.($font === 'baloo' ? 'Baloo2.ttf' : 'Manrope.ttf'));
    }

    private function c(string $name): int
    {
        $hex = ltrim(self::COLOURS[$name] ?? '#000000', '#');

        return (int) imagecolorallocate($this->im, (int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2)));
    }
}
