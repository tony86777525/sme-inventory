<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Rules\AccountPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class CreateFirstAdmin extends Command
{
    protected $signature = 'inventory:first-admin {email : 管理員電子郵件} {--name= : 管理員姓名}';

    protected $description = '建立第一個系統管理員';

    public function handle(): int
    {
        $role = Role::where('key', 'admin')->first();
        if (! $role) {
            $this->components->error('請先執行 php artisan db:seed。');

            return self::FAILURE;
        }

        if ($role->users()->exists()) {
            $this->components->error('系統已有管理員，請從管理後台新增帳號。');

            return self::FAILURE;
        }

        $minimum = AccountPassword::MIN_LENGTH;
        $password = $this->secret("請輸入至少 {$minimum} 個字元的密碼");
        $input = Validator::make([
            'name' => trim((string) ($this->option('name') ?: $this->ask('管理員姓名'))),
            'email' => mb_strtolower(trim((string) $this->argument('email'))),
            'password' => $password,
            'password_confirmation' => $this->secret('再次輸入密碼'),
        ], [
            'name' => 'required|string|max:255',
            'email' => 'required|email:rfc|max:255|unique:users,email',
            'password' => ['bail', 'required', 'string', 'confirmed', Password::min($minimum), new AccountPassword],
        ]);

        if ($input->fails()) {
            foreach ($input->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        $created = DB::transaction(function () use ($role, $input): bool {
            $role = Role::query()->lockForUpdate()->findOrFail($role->id);
            if ($role->users()->exists()) {
                return false;
            }

            $user = User::create($input->validated());
            $role->users()->attach($user);
            AuditLog::record($user, 'user.created', $user, ['roles' => ['admin']]);

            return true;
        });

        if (! $created) {
            $this->components->error('系統已有管理員。');

            return self::FAILURE;
        }

        $this->components->info('已建立管理員。登入後可新增帳號並指派作業角色。');

        return self::SUCCESS;
    }
}
