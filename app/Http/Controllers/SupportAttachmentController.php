<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\SupportMessage;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Serves one help desk screenshot from the private disk it is on - this
 * server, or a private bucket whose files have no address of their own.
 *
 * Reached only through a signed, expiring URL (the `signed` middleware), which
 * SupportMessage::attachmentUrls() hands to the student who owns the thread and
 * to the admin panel. An <img> tag cannot send a bearer token, so the signature
 * is the permission.
 */
final class SupportAttachmentController extends Controller
{
    public function __invoke(Media $media): StreamedResponse
    {
        abort_unless(
            $media->model_type === (new SupportMessage)->getMorphClass()
                && $media->collection_name === SupportMessage::ATTACHMENTS,
            404,
        );

        $disk = Storage::disk($media->disk);
        $path = $media->getPathRelativeToRoot();

        abort_unless($disk->exists($path), 404);

        return $disk->response($path, $media->file_name, [
            'Content-Type' => $media->mime_type ?? 'application/octet-stream',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
