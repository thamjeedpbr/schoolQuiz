<?php

declare(strict_types=1);

namespace App\Models\Mcp;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * A one-time authorization code, minted when an admin approves an assistant on
 * the consent screen and swapped for tokens (with the PKCE verifier) seconds later.
 *
 * @property int $id
 * @property int $mcp_client_id
 * @property int $user_id
 * @property string $redirect_uri
 * @property string $code_challenge
 * @property string $access
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 */
final class McpAuthCode extends Model
{
    protected $fillable = [
        'code_hash', 'mcp_client_id', 'user_id', 'redirect_uri',
        'code_challenge', 'access', 'resource', 'expires_at', 'used_at',
    ];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'used_at' => 'datetime'];
    }
}
