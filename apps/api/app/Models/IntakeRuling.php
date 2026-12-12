<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['event_id', 'kind', 'active', 'user_id'])]
class IntakeRuling extends Model
{
    use HasUlids;

    public const WRONG_SLOT_ZERO = 'wrong_slot_zero';

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
