<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['day_registration_id', 'event_day_id', 'player_id'])]
class DayRegistrationPlayer extends Model
{
    use HasUlids;

    public function registration(): BelongsTo
    {
        return $this->belongsTo(DayRegistration::class, 'day_registration_id');
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }
}
