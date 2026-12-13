<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Spatie\Permission\Models\Role;

class UserRoleController extends Controller
{
    public function index(): View
    {
        return view('admin.users', ['users' => User::with('roles')->orderBy('name')->paginate(20)]);
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        abort_if($user->is($request->user()), 403, 'Role sendiri tidak bisa diubah.');
        $data = $request->validate(['role' => ['required', Rule::in(User::ROLES)]]);
        $user->syncRoles(Role::findOrCreate($data['role'], 'web'));

        return back();
    }
}
