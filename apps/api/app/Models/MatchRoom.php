<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['match_id', 'code', 'password', 'note', 'created_by', 'notified_at', 'notified_count'])]
class MatchRoom extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['password' => 'encrypted', 'notified_at' => 'datetime', 'notified_count' => 'integer'];
    }

    public function match(): BelongsTo
    {
        return $this->belongsTo(CompetitionMatch::class, 'match_id');
    }
}
