<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['user_id', 'event_id', 'title', 'messages'])]
class InvestigatorChat extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return ['messages' => 'array'];
    }
}
