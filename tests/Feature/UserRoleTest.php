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

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.users'))->assertRedirect(route('login'));
        $this->put(route('admin.users.update', User::factory()->create()), ['role' => 'admin'])
            ->assertRedirect(route('login'));
    }

    public function test_operator_cannot_change_roles(): void
    {
        $operator = User::factory()->create();
        $operator->assignRole(Role::findOrCreate('operator', 'web'));
        $other = User::factory()->create();

        $this->actingAs($operator)->put(route('admin.users.update', $other), ['role' => 'admin'])->assertForbidden();
        $this->actingAs($operator)->put(route('admin.users.update', $operator), ['role' => 'admin'])->assertForbidden();

        $this->assertFalse($other->fresh()->hasRole('admin'));
        $this->assertFalse($operator->fresh()->hasRole('admin'));
    }

    public function test_admin_cannot_change_own_role(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));

        $this->actingAs($admin)->put(route('admin.users.update', $admin), ['role' => 'operator'])->assertForbidden();

        $admin = $admin->fresh();
        $this->assertTrue($admin->hasRole('admin'));
        $this->assertFalse($admin->hasRole('operator'));
    }

    public function test_admin_role_change_replaces_previous_role(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $other = User::factory()->create();
        $other->assignRole(Role::findOrCreate('operator', 'web'));

        $this->actingAs($admin)->from(route('admin.users'))
            ->put(route('admin.users.update', $other), ['role' => 'admin'])
            ->assertRedirect(route('admin.users'));

        $other = $other->fresh();
        $this->assertTrue($other->hasRole('admin'));
        $this->assertFalse($other->hasRole('operator'));
    }

    public function test_admin_cannot_assign_unknown_role(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        $other = User::factory()->create();

        foreach (['superuser', '', null] as $role) {
            $this->actingAs($admin)->from(route('admin.users'))
                ->put(route('admin.users.update', $other), ['role' => $role])
                ->assertSessionHasErrors('role');
        }

        $this->assertCount(0, $other->fresh()->roles);
        $this->assertDatabaseMissing('roles', ['name' => 'superuser']);
    }

    public function test_user_list_shows_every_account(): void
    {
        $admin = User::factory()->create(['name' => 'Admin Utama']);
        $admin->assignRole(Role::findOrCreate('admin', 'web'));
        User::factory()->create(['name' => 'Operator Kedua']);

        $this->actingAs($admin)->get(route('admin.users'))
            ->assertOk()
            ->assertSee('Admin Utama')
            ->assertSee('Operator Kedua');
    }
}
