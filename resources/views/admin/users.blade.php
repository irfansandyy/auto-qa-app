<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Kelola pengguna</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 48rem; margin: 2rem auto; padding: 0 1rem; }
        table { width: 100%; border-collapse: collapse; }
        td, th { text-align: left; padding: .5rem; border-bottom: 1px solid #ccc; }
    </style>
</head>
<body>
    <p><a href="{{ route('dashboard') }}">Kembali ke dashboard</a></p>
    <h1>Kelola pengguna</h1>
    <table>
        <tr><th>Nama</th><th>Email</th><th>Role</th></tr>
        @foreach ($users as $user)
            <tr>
                <td>{{ $user->name }}</td>
                <td>{{ $user->email }}</td>
                <td>
                    @if ($user->is(auth()->user()))
                        {{ $user->getRoleNames()->first() }}
                    @else
                        <form method="POST" action="{{ route('admin.users.update', $user) }}">
                            @csrf
                            @method('PUT')
                            <select name="role">
                                @foreach (\App\Models\User::ROLES as $role)
                                    <option value="{{ $role }}" @selected($user->hasRole($role))>{{ $role }}</option>
                                @endforeach
                            </select>
                            <button>Simpan</button>
                        </form>
                    @endif
                </td>
            </tr>
        @endforeach
    </table>
    {{ $users->links() }}
</body>
</html>
