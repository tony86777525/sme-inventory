<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

class OrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('manager', 'warehouse', 'purchasing', 'sales');
    }

    public function viewType(User $user, string $type): bool
    {
        return in_array($type, ['purchase', 'sales'], true)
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
            'sales' => $user->hasRole('sales'),
            null => $user->hasRole('purchasing', 'sales'),
            default => false,
        };
    }

    public function update(User $user, Order $order): bool
    {
        return $this->create($user, $order->type);
    }

    public function confirm(User $user, Order $order): bool
    {
        return $this->update($user, $order);
    }

    public function reducePurchaseQuantities(User $user, Order $order): bool
    {
        return $order->type === 'purchase' && $user->hasRole('purchasing');
    }

    public function supplement(User $user, Order $order): bool
    {
        return $this->reducePurchaseQuantities($user, $order);
    }

    public function void(User $user, Order $order): bool
    {
        return $this->update($user, $order);
    }

    public function close(User $user, Order $order): bool
    {
        return $user->hasRole('manager');
    }
}
