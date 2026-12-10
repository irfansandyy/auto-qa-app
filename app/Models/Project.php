<?php

namespace App\Models;

use App\Services\QaSectors;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Project extends Model
{
    use HasFactory;

    protected $guarded = ['id', 'slug', 'run_sequence', 'run_preferences_version', 'website_test_account'];

    protected $hidden = ['website_test_account'];

    protected static function booted(): void
    {
        static::creating(function (Project $project): void {
            $project->slug = self::slugStem($project->name).'-p'.strtolower((string) Str::ulid());
        });
    }

    public static function slugStem(string $name): string
    {
        $stem = rtrim(substr(Str::slug($name), 0, 80), '-');

        return $stem === '' ? 'project' : $stem;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    protected function casts(): array
    {
        return ['connection' => 'array', 'qa_sectors' => 'array', 'run_preferences' => 'array',
            'run_preferences_version' => 'integer', 'website_test_account' => 'encrypted:array'];
    }

    /** @return list<string> */
    public function qaSectors(): array
    {
        return QaSectors::selected($this->qa_sectors);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(QaRun::class)->latest('number');
    }

    public function qaMemories(): HasMany
    {
        return $this->hasMany(ProjectQaMemoryEntry::class);
    }
}
