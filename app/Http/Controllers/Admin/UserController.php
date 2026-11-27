<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $users = User::query()
            ->with('roles')
            ->when(! $request->user()->isPrivilegedAdmin(), fn ($q) => $q->where('is_admin', false)->where('can_access_admin', false)->whereDoesntHave('roles', fn ($r) => $r->whereIn('name', ['super-admin', 'editor', 'author'])))
            ->when($request->search, function ($query, $search) {
                $query->where(fn ($q) => $q->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            })
            ->latest()
            ->paginate(10)
            ->withQueryString();

        $roles = Role::where('guard_name', 'web')->when(! $request->user()->isPrivilegedAdmin(), fn ($q) => $q->where('name', 'viewer'))->get();

        return Inertia::render('Admin/Users/Index', [
            'users' => $users,
            'roles' => $roles,
            'filters' => $request->only(['search']),
        ]);
    }

    public function store(UserRequest $request)
    {
        $validated = $request->validated();

        $user = User::create([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'is_admin' => $request->user()->isPrivilegedAdmin() && $validated['role'] === 'super-admin',
            'can_access_admin' => $request->user()->isPrivilegedAdmin() && ($validated['can_access_admin'] ?? in_array($validated['role'], ['editor', 'author', 'super-admin'])),
            'must_change_password' => true,
        ]);

        $user->assignRole($validated['role']);

        return redirect()->route('admin.users.index')
            ->with('success', 'User created successfully.');
    }

    public function update(UserRequest $request, User $user)
    {
        $validated = $request->validated();

        $user->update([
            'name' => $validated['name'],
            'email' => $validated['email'],
            ...($request->user()->isPrivilegedAdmin() && isset($validated['role']) ? ['is_admin' => $validated['role'] === 'super-admin'] : []),
            ...($request->user()->isPrivilegedAdmin() && array_key_exists('can_access_admin', $validated) ? ['can_access_admin' => $validated['can_access_admin']] : []),
        ]);

        if ($request->filled('password')) {
            $user->update([
                'password' => Hash::make($validated['password']),
            ]);
        }

        if (isset($validated['role'])) {
            $user->syncRoles([$validated['role']]);
        }

        return redirect()->back()
            ->with('success', 'User updated successfully.');
    }

    public function destroy(User $user)
    {
        abort_unless(auth()->user()->isPrivilegedAdmin() || (! $user->is_admin && ! $user->can_access_admin && ! $user->hasRole(['super-admin', 'editor', 'author'])), 403);
        if ($user->id === Auth::id()) {
            return redirect()->back()->with('error', 'You cannot delete your own account.');
        }

        $user->delete();

        return redirect()->route('admin.users.index')
            ->with('success', 'User deleted successfully.');
    }

    public function suspend(User $user)
    {
        abort_unless(auth()->user()->isPrivilegedAdmin() || (! $user->is_admin && ! $user->can_access_admin && ! $user->hasRole(['super-admin', 'editor', 'author'])), 403);
        if ($user->id === Auth::id()) {
            return redirect()->back()->with('error', 'You cannot suspend your own account.');
        }

        $user->update(['suspended_at' => now()]);

        return redirect()->back()
            ->with('success', 'User suspended successfully.');
    }

    public function unsuspend(User $user)
    {
        abort_unless(auth()->user()->isPrivilegedAdmin() || (! $user->is_admin && ! $user->can_access_admin && ! $user->hasRole(['super-admin', 'editor', 'author'])), 403);
        $user->update(['suspended_at' => null]);

        return redirect()->back()
            ->with('success', 'User unsuspended successfully.');
    }
}
