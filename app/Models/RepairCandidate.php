<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RepairCandidate extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['files'];

    protected function casts(): array
    {
        return ['files' => 'array', 'finding_ids' => 'array', 'verification' => 'array'];
    }
}
