<?php

namespace App\Policies;

use App\Models\User;

class ProductionProductPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('manager', 'warehouse', 'material_issuer');
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasRole('manager');
    }

    public function update(User $user): bool
    {
        return $this->create($user);
    }
}
