<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProjectQaMemoryEntry extends Model
{
    protected $table = 'project_qa_memories';

    protected $guarded = ['id'];

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(QaRun::class, 'qa_run_id');
    }
}
