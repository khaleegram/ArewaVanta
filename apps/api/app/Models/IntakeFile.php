<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['draft_id', 'disk', 'path', 'name', 'mime', 'sha256'])]
class IntakeFile extends Model
{
    use HasUlids;
}
