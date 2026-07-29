<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Append-only XP ledger. student_profiles.xp_total caches the sum of these rows;
 * if the two ever disagree, the ledger is the truth.
 */
final class XpTransaction extends BaseModel
{
    public const UPDATED_AT = null;

    protected $fillable = ['student_id', 'amount', 'reason', 'source_type', 'source_id'];

    protected function casts(): array
    {
        return ['amount' => 'integer'];
    }

    /** @return BelongsTo<Student, $this> */
    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    /** @return MorphTo<\Illuminate\Database\Eloquent\Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }
}
