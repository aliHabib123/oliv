<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Card 10.10: whether one before-publish Setup step is required of every client. Read and saved only
 * through SetupRules; a step without a row is required.
 *
 * @property string $step
 * @property bool $required
 * @property ?int $updated_by
 */
class SetupStepRule extends Model
{
    protected $fillable = ['step', 'required', 'updated_by'];

    protected function casts(): array
    {
        return ['required' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
