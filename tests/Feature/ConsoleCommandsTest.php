<?php

namespace Tests\Feature;

use App\Models\Finding;
use App\Models\QaRun;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ConsoleCommandsTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_user_role_assigns_admin_role(): void
    {
        $user = User::factory()->create(['email' => 'qa@example.test']);

        $this->artisan('user:role', ['email' => 'qa@example.test', 'role' => 'admin'])
            ->expectsOutput('qa@example.test sekarang admin.')
            ->assertSuccessful();

        $this->assertTrue($user->fresh()->hasRole('admin'));
    }

    public function test_user_role_replaces_previous_role(): void
    {
        $user = User::factory()->create(['email' => 'qa@example.test']);
        $user->assignRole(Role::findOrCreate('admin', 'web'));

        $this->artisan('user:role', ['email' => 'qa@example.test', 'role' => 'operator'])
            ->assertSuccessful();

        $user = $user->fresh();
        $this->assertTrue($user->hasRole('operator'));
        $this->assertFalse($user->hasRole('admin'));
    }

    public function test_user_role_rejects_unknown_email(): void
    {
        $this->artisan('user:role', ['email' => 'missing@example.test', 'role' => 'admin'])
            ->expectsOutput('Email atau role tidak dikenal.')
            ->assertFailed();
    }

    public function test_user_role_rejects_unknown_role(): void
    {
        $user = User::factory()->create(['email' => 'qa@example.test']);

        $this->artisan('user:role', ['email' => 'qa@example.test', 'role' => 'superuser'])
            ->expectsOutput('Email atau role tidak dikenal.')
            ->assertFailed();

        $this->assertFalse($user->fresh()->hasRole('superuser'));
        $this->assertDatabaseMissing('roles', ['name' => 'superuser']);
    }

    public function test_create_operator_refuses_non_interactive_terminal(): void
    {
        $this->artisan('autoqa:create-operator', ['--no-interaction' => true])
            ->expectsOutput('Run this command from an interactive terminal.')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_create_operator_creates_account_with_operator_role(): void
    {
        $this->artisan('autoqa:create-operator')
            ->expectsQuestion('Name', '  Operator Satu  ')
            ->expectsQuestion('Email', ' Operator@Example.TEST ')
            ->expectsQuestion('Password', 'kata-sandi-kuat-123')
            ->expectsQuestion('Confirm password', 'kata-sandi-kuat-123')
            ->assertSuccessful();

        $operator = User::query()->sole();
        $this->assertSame('Operator Satu', $operator->name);
        $this->assertSame('operator@example.test', $operator->email);
        $this->assertTrue(Hash::check('kata-sandi-kuat-123', $operator->password));
        $this->assertTrue($operator->hasRole('operator'));
    }

    public function test_create_operator_rejects_mismatched_password_confirmation(): void
    {
        $this->artisan('autoqa:create-operator')
            ->expectsQuestion('Name', 'Operator Satu')
            ->expectsQuestion('Email', 'operator@example.test')
            ->expectsQuestion('Password', 'kata-sandi-kuat-123')
            ->expectsQuestion('Confirm password', 'kata-sandi-lain-456')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_create_operator_rejects_duplicate_email(): void
    {
        User::factory()->create(['email' => 'operator@example.test']);

        $this->artisan('autoqa:create-operator')
            ->expectsQuestion('Name', 'Operator Dua')
            ->expectsQuestion('Email', 'operator@example.test')
            ->expectsQuestion('Password', 'kata-sandi-kuat-123')
            ->expectsQuestion('Confirm password', 'kata-sandi-kuat-123')
            ->assertFailed();

        $this->assertDatabaseCount('users', 1);
    }

    public function test_create_operator_rejects_short_password(): void
    {
        $this->artisan('autoqa:create-operator')
            ->expectsQuestion('Name', 'Operator Satu')
            ->expectsQuestion('Email', 'operator@example.test')
            ->expectsQuestion('Password', 'pendek')
            ->expectsQuestion('Confirm password', 'pendek')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_qa_report_prints_markdown_for_run(): void
    {
        $run = QaRun::factory()->create([
            'status' => 'completed',
            'report' => ['summary' => 'Satu masalah ditemukan.'],
        ]);
        Finding::query()->create([
            'run_id' => $run->id,
            'severity' => 'high',
            'title' => 'Checkout returns 500',
            'expected' => 'Checkout page loads.',
            'actual' => 'Server error.',
        ]);

        // The report is printed in a single write, so read the whole output at once.
        $this->assertSame(0, Artisan::call('qa:report', ['run' => $run->id]));
        $output = Artisan::output();

        $this->assertStringContainsString('# Laporan QA: run #'.$run->number, $output);
        $this->assertStringContainsString('Satu masalah ditemukan.', $output);
        $this->assertStringContainsString('### [high] Checkout returns 500', $output);
    }
}
