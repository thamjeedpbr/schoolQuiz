<?php

declare(strict_types=1);

namespace App\Models;

/**
 * One WhatsApp form sent to one number - docs/whatsapp-assistant.md.
 *
 * @property int $id
 * @property string $token_hash
 * @property string $purpose
 * @property string $phone
 * @property string $wa_id
 * @property array<string, mixed>|null $answers
 * @property \Carbon\CarbonImmutable $expires_at
 * @property \Carbon\CarbonImmutable|null $completed_at
 * @property int|null $user_id
 */
final class WhatsappFlowSession extends BaseModel
{
    protected $fillable = ['token_hash', 'purpose', 'phone', 'wa_id', 'answers', 'expires_at', 'completed_at', 'user_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'answers' => 'array',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /** The open form this token belongs to, or null. */
    public static function open(string $token, string $purpose): ?self
    {
        return $token === '' ? null : self::query()
            ->where('token_hash', hash('sha256', $token))
            ->where('purpose', $purpose)
            ->whereNull('completed_at')
            ->where('expires_at', '>', now())
            ->first();
    }
}
