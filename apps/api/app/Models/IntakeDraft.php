<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['event_id', 'match_id', 'user_id', 'status', 'game', 'reading', 'decisions', 'draft', 'base_lock_version', 'version', 'error', 'published_at', 'undo'])]
class IntakeDraft extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['game' => 'array', 'reading' => 'array', 'decisions' => 'array', 'draft' => 'array', 'published_at' => 'datetime', 'undo' => 'array'];
    }

    public function files(): HasMany
    {
        return $this->hasMany(IntakeFile::class, 'draft_id');
    }

    public function match(): BelongsTo
    {
        return $this->belongsTo(CompetitionMatch::class, 'match_id');
    }
}
