<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class UserRoleTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_change_another_users_role(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $other = User::factory()->create();

        $this->actingAs($admin)->get(route('admin.users'))->assertOk();
        $this->actingAs($admin)->put(route('admin.users.update', $other), ['role' => 'operator']);

        $this->assertTrue($other->fresh()->hasRole('operator'));
    }

    public function test_non_admin_is_forbidden(): void
    {
        $this->actingAs(User::factory()->create())->get(route('admin.users'))->assertForbidden();
    }
}
