<?php

namespace App\Policies;

use App\Models\ManufacturingOrder;
use App\Models\User;

class ManufacturingOrderPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('manager', 'warehouse', 'material_issuer');
    }

    public function view(User $user, ManufacturingOrder $order): bool
    {
        return $user->hasRole('manager', 'warehouse')
            || ($user->hasRole('material_issuer') && in_array($order->status, ['confirmed', 'closed'], true));
    }

    public function create(User $user): bool
    {
        return $user->hasRole('manager');
    }

    public function update(User $user, ManufacturingOrder $order): bool
    {
        return $this->create($user) && $order->status === 'draft';
    }

    public function confirm(User $user, ManufacturingOrder $order): bool
    {
        return $this->update($user, $order);
    }

    public function revise(User $user, ManufacturingOrder $order): bool
    {
        return $this->create($user) && $order->status === 'confirmed';
    }

    public function close(User $user, ManufacturingOrder $order): bool
    {
        return $this->revise($user, $order);
    }

    public function void(User $user, ManufacturingOrder $order): bool
    {
        return $this->create($user) && in_array($order->status, ['draft', 'confirmed'], true);
    }
}
