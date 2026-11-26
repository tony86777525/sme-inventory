<?php

namespace App\Policies;

use App\Models\User;

class MasterDataPolicy
{
    public function __construct(
        private readonly array $viewers,
        private readonly array $editors,
    ) {}

    public function viewAny(User $user): bool
    {
        return $user->hasRole('admin', ...$this->viewers);
    }

    public function view(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasRole('admin', ...$this->editors);
    }

    public function update(User $user): bool
    {
        return $this->create($user);
    }
}
