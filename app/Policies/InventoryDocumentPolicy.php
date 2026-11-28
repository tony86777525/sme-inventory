<?php

namespace App\Policies;

use App\Models\InventoryDocument;
use App\Models\User;

class InventoryDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('warehouse', 'manager', 'purchasing', 'sales');
    }

    public function viewType(User $user, string $type): bool
    {
        return match ($type) {
            'receipt' => $user->hasRole('warehouse', 'manager', 'purchasing'),
            'shipment' => $user->hasRole('warehouse', 'manager', 'sales'),
            'opening', 'adjustment', 'reversal' => $user->hasRole('warehouse', 'manager'),
            default => false,
        };
    }

    public function view(User $user, InventoryDocument $document): bool
    {
        return $this->viewType($user, $document->type);
    }

    public function create(User $user, ?string $type = null): bool
    {
        return match ($type) {
            'receipt', 'shipment' => $user->hasRole('warehouse'),
            'opening', 'adjustment' => $user->hasRole('manager'),
            null => $user->hasRole('warehouse', 'manager'),
            default => false,
        };
    }

    public function update(User $user, InventoryDocument $document): bool
    {
        return $this->create($user, $document->type);
    }

    public function post(User $user, InventoryDocument $document): bool
    {
        return $document->type === 'receipt'
            ? $this->postReceipt($user)
            : $this->update($user, $document);
    }

    public function postReceipt(User $user): bool
    {
        return $user->hasRole('purchasing');
    }

    public function confirmReceipt(User $user, InventoryDocument $document): bool
    {
        return $document->type === 'receipt' && $user->hasRole('warehouse');
    }

    public function void(User $user, InventoryDocument $document): bool
    {
        return $this->update($user, $document) || $user->hasRole('manager');
    }

    public function reverse(User $user, InventoryDocument $document): bool
    {
        return $user->hasRole('manager');
    }
}
