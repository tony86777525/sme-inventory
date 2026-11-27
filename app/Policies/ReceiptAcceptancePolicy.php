<?php

namespace App\Policies;

use App\Models\ReceiptAcceptance;
use App\Models\User;

class ReceiptAcceptancePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('sales', 'purchasing', 'manager');
    }

    public function view(User $user, ReceiptAcceptance $acceptance): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasRole('sales');
    }

    public function accept(User $user, ReceiptAcceptance $acceptance): bool
    {
        return $this->create($user);
    }
}
