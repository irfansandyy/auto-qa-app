<?php

namespace Database\Factories;

use App\Models\RepositoryAccessGrant;
use App\Models\User;
use App\Services\GitHub\GitHubAppClient;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<RepositoryAccessGrant>
 */
class RepositoryAccessGrantFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'repository' => 'example/laravel-demo',
            'installation_id' => null,
            'can_read' => true,
            'can_write' => true,
            'app_permissions' => GitHubAppClient::REQUIRED_PERMISSIONS,
            'missing_permissions' => [],
            'pending_permissions' => [],
            'pending_permissions_update' => false,
            'installation_url' => null,
            'source' => 'database',
            'verified_at' => now(),
        ];
    }

    public function readOnly(): static
    {
        return $this->state(fn (): array => [
            'can_write' => false,
            'app_permissions' => [
                'contents' => 'read',
                'pull_requests' => 'none',
                'checks' => 'none',
                'statuses' => 'none',
                'metadata' => 'read',
            ],
            'missing_permissions' => ['contents', 'pull_requests', 'checks', 'statuses'],
        ]);
    }

    public function github(int $installationId = 42): static
    {
        return $this->state(fn (): array => [
            'source' => 'github',
            'installation_id' => $installationId,
            'installation_url' => 'https://github.com/settings/installations/'.$installationId,
        ]);
    }
}
