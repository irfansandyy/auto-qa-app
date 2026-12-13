<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;

class SetUserRole extends Command
{
    protected $signature = 'user:role {email} {role : admin atau operator}';

    protected $description = 'Atur role seorang pengguna';

    public function handle(): int
    {
        $user = User::where('email', $this->argument('email'))->first();
        $role = $this->argument('role');
        if ($user === null || ! in_array($role, User::ROLES, true)) {
            $this->error('Email atau role tidak dikenal.');

            return self::FAILURE;
        }
        $user->syncRoles(Role::findOrCreate($role, 'web'));
        $this->info("{$user->email} sekarang {$role}.");

        return self::SUCCESS;
    }
}
