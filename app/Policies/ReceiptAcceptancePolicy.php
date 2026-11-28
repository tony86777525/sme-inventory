<?php

namespace App\Policies;

use App\Models\ReceiptAcceptance;
use App\Models\User;

class ReceiptAcceptancePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('purchasing', 'manager');
    }

    public function view(User $user, ReceiptAcceptance $acceptance): bool
    {
        return $this->viewAny($user);
    }

    public function create(User $user): bool
    {
        return $user->hasRole('purchasing');
    }

    public function reverse(User $user, ReceiptAcceptance $acceptance): bool
    {
        return $user->hasRole('manager') && $acceptance->receipt_id === null;
    }
}
