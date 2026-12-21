<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A number that has messaged our WhatsApp - docs/whatsapp-assistant.md.
 *
 * @property int $id
 * @property string $phone
 * @property string $wa_id
 * @property int|null $user_id
 * @property \Carbon\CarbonImmutable|null $last_inbound_at
 * @property array<string, mixed>|null $state
 */
final class WhatsappChat extends BaseModel
{
    protected $fillable = ['phone', 'wa_id', 'user_id', 'last_inbound_at', 'state'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'last_inbound_at' => 'datetime',
            'state' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Whether WhatsApp still lets us send this number a free-form message. */
    public function windowOpen(): bool
    {
        return $this->last_inbound_at !== null
            && $this->last_inbound_at->isAfter(now()->subHours((int) config('quiz.whatsapp_assistant.window_hours')));
    }
}
