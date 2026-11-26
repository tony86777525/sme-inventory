<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (Role::LABELS as $key => $name) {
            Role::updateOrCreate(['key' => $key], ['name' => $name]);
        }
    }
}
