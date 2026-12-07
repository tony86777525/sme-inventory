<?php

namespace App\Policies;

use App\Models\MaterialDocument;
use App\Models\User;

class MaterialDocumentPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole('manager', 'warehouse', 'material_issuer');
    }

    public function view(User $user, MaterialDocument $document): bool
    {
        return $user->hasRole('manager', 'warehouse')
            || ($user->hasRole('material_issuer') && $document->created_by === $user->id);
    }

    public function create(User $user, ?string $type = null): bool
    {
        return $user->hasRole('material_issuer') && ($type === null || in_array($type, ['issue', 'return'], true));
    }

    public function update(User $user, MaterialDocument $document): bool
    {
        return $this->create($user, $document->type) && $document->created_by === $user->id
            && in_array($document->status, ['draft', 'returned'], true);
    }

    public function submit(User $user, MaterialDocument $document): bool
    {
        return $this->update($user, $document);
    }

    public function void(User $user, MaterialDocument $document): bool
    {
        return $this->update($user, $document);
    }

    public function returnForCorrection(User $user, MaterialDocument $document): bool
    {
        return $user->hasRole('warehouse') && $document->status === 'submitted';
    }

    public function reverse(User $user, MaterialDocument $document): bool
    {
        return $user->hasRole('manager');
    }

    public function confirm(User $user, MaterialDocument $document): bool
    {
        return $this->returnForCorrection($user, $document);
    }
}
