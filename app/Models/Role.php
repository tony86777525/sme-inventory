<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

#[Fillable(['key', 'name'])]
class Role extends Model
{
    public const LABELS = [
        'admin' => '系統管理員',
        'purchasing' => '採購',
        'material_issuer' => '領料',
        'warehouse' => '倉管',
        'manager' => '主管',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }
}
