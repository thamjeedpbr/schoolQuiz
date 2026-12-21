<?php

declare(strict_types=1);

namespace App\Models\Mcp;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One AI assistant connected to one admin user - an OAuth grant (Claude,
 * ChatGPT, …) or a personal token. Refreshing an OAuth token rotates the hashes
 * on this same row, so the row IS the connection the admin sees and revokes.
 *
 * @property int $id
 * @property string $uuid
 * @property int $user_id
 * @property int|null $mcp_client_id
 * @property string $name
 * @property string $type
 * @property string $access
 * @property string $token_prefix
 * @property string $access_token_hash
 * @property CarbonImmutable|null $access_expires_at
 * @property string|null $refresh_token_hash
 * @property string|null $previous_refresh_token_hash
 * @property CarbonImmutable|null $refresh_expires_at
 * @property CarbonImmutable|null $refresh_rotated_at
 * @property CarbonImmutable|null $last_used_at
 * @property string|null $last_ip
 * @property int $calls_count
 * @property CarbonImmutable|null $revoked_at
 * @property int|null $revoked_by
 * @property CarbonImmutable $created_at
 * @property-read User|null $user
 * @property-read McpClient|null $client
 */
final class McpConnection extends Model
{
    public const ACCESS_READ = 'read';

    public const ACCESS_WRITE = 'write';

    public const TYPE_OAUTH = 'oauth';

    public const TYPE_TOKEN = 'token';

    protected $fillable = [
        'uuid', 'user_id', 'mcp_client_id', 'name', 'type', 'access',
        'token_prefix', 'access_token_hash', 'access_expires_at', 'refresh_token_hash',
        'previous_refresh_token_hash', 'refresh_expires_at', 'refresh_rotated_at',
        'last_used_at', 'last_ip', 'last_user_agent', 'calls_count', 'revoked_at', 'revoked_by',
    ];

    protected $hidden = ['access_token_hash', 'refresh_token_hash', 'previous_refresh_token_hash'];

    protected function casts(): array
    {
        return [
            'access_expires_at' => 'datetime',
            'refresh_expires_at' => 'datetime',
            'refresh_rotated_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
            'calls_count' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        self::creating(function (McpConnection $connection): void {
            $connection->uuid ??= (string) Str::uuid();
        });
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<McpClient, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(McpClient::class, 'mcp_client_id');
    }

    /** @return HasMany<McpToolCall, $this> */
    public function toolCalls(): HasMany
    {
        return $this->hasMany(McpToolCall::class);
    }

    public function canWrite(): bool
    {
        return $this->access === self::ACCESS_WRITE;
    }

    /**
     * Not revoked, and either refreshable or holding an unexpired token.
     *
     * @param  Builder<McpConnection>  $query
     * @return Builder<McpConnection>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where(function (Builder $q): void {
            $q->where(fn (Builder $q) => $q->whereNotNull('refresh_token_hash')->where('refresh_expires_at', '>', now()))
                ->orWhere(fn (Builder $q) => $q->whereNull('refresh_token_hash')->where(
                    fn (Builder $q) => $q->whereNull('access_expires_at')->orWhere('access_expires_at', '>', now()),
                ));
        });
    }

    public function status(): string
    {
        if ($this->revoked_at !== null) {
            return 'revoked';
        }

        $expired = $this->refresh_token_hash !== null
            ? ($this->refresh_expires_at?->isPast() ?? true)
            : ($this->access_expires_at?->isPast() ?? false);

        return $expired ? 'expired' : 'active';
    }

    /** When the admin will have to connect again. */
    public function expiresAt(): ?CarbonImmutable
    {
        return $this->type === self::TYPE_TOKEN ? $this->access_expires_at : $this->refresh_expires_at;
    }

    public function revoke(?int $byUserId = null): void
    {
        $this->forceFill([
            'revoked_at' => now(),
            'revoked_by' => $byUserId,
            'refresh_token_hash' => null,
            'previous_refresh_token_hash' => null,
        ])->save();
    }
}
