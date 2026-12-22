<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['name', 'code', 'normalized_name', 'description', 'is_active'])]
class DisposalMethod extends Model
{
    public static function normalize(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function disposals(): HasMany
    {
        return $this->hasMany(AssetDisposal::class);
    }
}
