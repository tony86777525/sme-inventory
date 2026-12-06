<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('manager', 'warehouse', 'purchasing');
    }

    public function viewType(User $user, string $type): bool
    {
        return in_array($type, ['purchase'], true)
            && ($user->hasRole('manager', 'warehouse') || $this->create($user, $type));
    }

    public function view(User $user, Order $order): bool
    {
        return $this->viewType($user, $order->type);
    }

    public function create(User $user, ?string $type = null): bool
    {
        return match ($type) {
            'purchase' => $user->hasRole('purchasing'),
            null => $user->hasRole('purchasing'),
            default => false,
        };
    }

    public function update(User $user, Order $order): bool
    {
        return $this->create($user, $order->type);
    }

    public function supplement(User $user, Order $order): bool
    {
        return $order->type === 'purchase' && $user->hasRole('purchasing');
    }
}
