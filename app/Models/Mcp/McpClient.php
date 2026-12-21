<?php

declare(strict_types=1);

namespace App\Models\Mcp;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An AI assistant app registered through OAuth dynamic client registration.
 *
 * Registration is open (that is how Claude and ChatGPT add a connector), so a
 * client row proves nothing on its own: the admin's consent is what grants access.
 *
 * @property int $id
 * @property string $client_id
 * @property string|null $client_secret_hash
 * @property string $name
 * @property list<string> $redirect_uris
 * @property string|null $client_uri
 * @property string|null $logo_uri
 */
final class McpClient extends Model
{
    protected $fillable = [
        'client_id', 'client_secret_hash', 'name', 'redirect_uris', 'client_uri',
        'logo_uri', 'token_endpoint_auth_method', 'registration_ip',
    ];

    protected $hidden = ['client_secret_hash'];

    protected function casts(): array
    {
        return ['redirect_uris' => 'array'];
    }

    /** @return HasMany<McpConnection, $this> */
    public function connections(): HasMany
    {
        return $this->hasMany(McpConnection::class, 'mcp_client_id');
    }

    public function isConfidential(): bool
    {
        return $this->client_secret_hash !== null;
    }
}
