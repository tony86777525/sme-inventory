<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Rules\AccountPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ManageUserAccount
{
    public function save(User $actor, array $input, ?User $record = null): User
    {
        Gate::forUser($actor)->authorize($record ? 'update' : 'create', $record ?? User::class);

        return DB::transaction(function () use ($actor, $input, $record): User {
            // Lock role changes so two administrators cannot remove each other's access.
            $adminRoleId = Role::query()->where('key', 'admin')->lockForUpdate()->firstOrFail()->getKey();
            $actor = User::query()
                ->with(['roles' => fn ($roles) => $roles->lockForUpdate()])
                ->lockForUpdate()
                ->findOrFail($actor->getKey());
            $record = $record?->newQuery()->lockForUpdate()->findOrFail($record->getKey());
            Gate::forUser($actor)->authorize($record ? 'update' : 'create', $record ?? User::class);

            $data = Validator::make($input, [
                'name' => ['required', 'string', 'max:255'],
                'email' => ['required', 'email', 'max:255', Rule::unique(User::class)->ignore($record)],
                'password' => ['bail', $record ? 'nullable' : 'required', 'string', 'min:'.AccountPassword::MIN_LENGTH, new AccountPassword],
                'is_active' => ['required', 'boolean'],
                'role_ids' => ['required', 'array', 'min:1'],
                'role_ids.*' => ['required', 'integer', 'distinct', Rule::exists(Role::class, 'id')],
            ], attributes: [
                'name' => '姓名',
                'email' => '電子郵件',
                'password' => '密碼',
                'is_active' => '啟用狀態',
                'role_ids' => '角色',
                'role_ids.*' => '角色',
            ])->validate();

            $roleIds = array_map('intval', $data['role_ids']);
            $active = (bool) $data['is_active'];

            if ($record?->is($actor)) {
                if (! $active) {
                    throw ValidationException::withMessages(['is_active' => '無法停用目前登入的帳號。']);
                }

                if (! in_array((int) $adminRoleId, $roleIds, true)) {
                    throw ValidationException::withMessages(['role_ids' => '請保留目前登入帳號的管理員角色。']);
                }
            }

            $user = $record ?? new User;
            $wasActive = $user->is_active;
            $beforeRoles = $record ? $user->roles()->orderBy('roles.key')->pluck('roles.key')->all() : [];
            $afterRoles = Role::query()->whereKey($roleIds)->orderBy('key')->pluck('key')->all();

            $user->name = $data['name'];
            $user->email = $data['email'];
            $user->is_active = $active;

            if (filled($data['password'] ?? null)) {
                $user->password = Hash::make($data['password']);
            }

            $user->save();
            $user->roles()->sync($roleIds);

            if (! $record) {
                AuditLog::record($actor, 'user.created', $user, ['is_active' => $active]);
            } elseif ($wasActive !== $active) {
                AuditLog::record($actor, 'user.status_changed', $user, ['before' => $wasActive, 'after' => $active]);
            }

            if ($beforeRoles !== $afterRoles) {
                AuditLog::record($actor, 'user.roles_changed', $user, ['before' => $beforeRoles, 'after' => $afterRoles]);
            }

            return $user;
        }, attempts: 3);
    }
}
