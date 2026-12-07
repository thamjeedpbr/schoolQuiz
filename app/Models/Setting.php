<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One switch an administrator flips from the panel (Settings) without a deploy.
 *
 * Read through Support\AppSettings, never directly - that is where the fallback
 * to config/quiz.php and the cache live.
 *
 * @property int $id
 * @property string $key
 * @property mixed $value
 * @property int|null $updated_by
 */
final class Setting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    protected function casts(): array
    {
        return [
            'value' => 'json',
        ];
    }
}
