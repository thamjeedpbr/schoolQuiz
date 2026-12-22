<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SupportSender;
use App\Services\Uploads\StorageDisks;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\URL;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * One message in a help desk thread: text, screenshots, or both.
 *
 * Screenshots are kept on the PRIVATE disk - a child's screen can show their
 * name, school or anything else - and are only reachable through short-lived
 * signed URLs (`attachmentUrls`).
 *
 * @property int $id
 * @property int $support_ticket_id
 * @property SupportSender $sender
 * @property int|null $user_id
 * @property string|null $body
 * @property CarbonImmutable $created_at
 */
final class SupportMessage extends BaseModel implements HasMedia
{
    use InteractsWithMedia;

    public const ATTACHMENTS = 'attachments';

    protected $fillable = ['support_ticket_id', 'sender', 'user_id', 'body'];

    protected function casts(): array
    {
        return [
            'sender' => SupportSender::class,
        ];
    }

    public function registerMediaCollections(): void
    {
        $this->addMediaCollection(self::ATTACHMENTS)
            ->useDisk(StorageDisks::forPrivateFiles())
            ->acceptsMimeTypes(['image/jpeg', 'image/png', 'image/webp']);
    }

    /** @return BelongsTo<SupportTicket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Signed, expiring links to each screenshot - usable straight in an <img>,
     * which cannot send a bearer token.
     *
     * @return list<array{id: int, url: string, name: string, mime_type: string|null, size: int}>
     */
    public function attachmentUrls(): array
    {
        $expires = now()->addMinutes((int) config('quiz.support.attachment_url_minutes'));

        return $this->getMedia(self::ATTACHMENTS)
            ->map(fn (Media $media): array => [
                'id' => (int) $media->id,
                'url' => URL::temporarySignedRoute('support.attachments.show', $expires, ['media' => $media->id]),
                'name' => $media->file_name,
                'mime_type' => $media->mime_type,
                'size' => (int) $media->size,
            ])
            ->values()
            ->all();
    }
}
