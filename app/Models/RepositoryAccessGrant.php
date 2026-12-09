<?php

namespace App\Models;

use Database\Factories\RepositoryAccessGrantFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RepositoryAccessGrant extends Model
{
    /** @use HasFactory<RepositoryAccessGrantFactory> */
    use HasFactory;

    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'installation_id' => 'integer',
            'can_read' => 'boolean',
            'can_write' => 'boolean',
            'app_permissions' => 'array',
            'missing_permissions' => 'array',
            'pending_permissions' => 'array',
            'pending_permissions_update' => 'boolean',
            'verified_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function hasFullAccess(): bool
    {
        return $this->can_read
            && $this->can_write
            && empty($this->missing_permissions)
            && empty($this->pending_permissions)
            && ! $this->pending_permissions_update;
    }
}
