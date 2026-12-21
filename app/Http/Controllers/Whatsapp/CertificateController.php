<?php

declare(strict_types=1);

namespace App\Http\Controllers\Whatsapp;

use App\Actions\FindTopperTitles;
use App\Models\Student;
use App\Services\Certificates\CertificateImage;
use App\Support\AppSettings;
use Illuminate\Http\Response;

/**
 * The certificate picture the WhatsApp assistant sends - docs/whatsapp-assistant.md.
 *
 * QuikPair fetches it from the link in the message, so it is a short-lived
 * signed URL (the `signed` middleware) and not behind a login. It shows the
 * child's best place right now, drawn the way the website draws it.
 */
final class CertificateController
{
    public function __invoke(Student $student, FindTopperTitles $titles, CertificateImage $image): Response
    {
        abort_unless(AppSettings::certificatesEnabled(), 404);

        $title = $titles($student)[0] ?? null;
        abort_if($title === null, 404);

        $png = $image->png(
            $title,
            (string) $student->name,
            $student->schoolLabel(),
            $student->gender,
            $student->examCategory?->code,
            now()->toImmutable(),
        );

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'inline; filename="'.self::fileName((string) $student->name).'"',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /** "hywill-certificate-ammu-krishna.png", like the website's download. */
    public static function fileName(string $name): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');

        return 'hywill-certificate-'.($slug !== '' ? $slug : 'topper').'.png';
    }
}
