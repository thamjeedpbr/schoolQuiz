<?php

declare(strict_types=1);

namespace App\Models\Mcp;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One tool an assistant ran - the audit trail behind System -> AI connectors.
 *
 * @property int $id
 * @property int $mcp_connection_id
 * @property string $tool
 * @property string|null $summary
 * @property bool $is_error
 * @property string|null $error
 * @property int $duration_ms
 * @property CarbonImmutable $created_at
 */
final class McpToolCall extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'mcp_connection_id', 'user_id', 'tool', 'summary', 'is_error', 'error', 'duration_ms',
    ];

    protected function casts(): array
    {
        return ['is_error' => 'boolean', 'created_at' => 'datetime'];
    }

    /** @return BelongsTo<McpConnection, $this> */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(McpConnection::class, 'mcp_connection_id');
    }
}
