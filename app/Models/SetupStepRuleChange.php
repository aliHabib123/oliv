<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.10: one change staff made to a Setup rule (SetupRules::save()), kept for good: who made
 * which step Required or Optional, and when.
 *
 * @property string $step
 * @property bool $required
 * @property ?int $changed_by
 */
class SetupStepRuleChange extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['step', 'required', 'changed_by'];

    protected function casts(): array
    {
        return ['required' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function changer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
