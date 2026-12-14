<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['event_day_id', 'squad_id', 'slot_number', 'registered_by'])]
class DayRegistration extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['slot_number' => 'integer'];
    }

    public function day(): BelongsTo
    {
        return $this->belongsTo(EventDay::class, 'event_day_id');
    }

    public function squad(): BelongsTo
    {
        return $this->belongsTo(Squad::class);
    }

    public function starters(): HasMany
    {
        return $this->hasMany(DayRegistrationPlayer::class);
    }
}
