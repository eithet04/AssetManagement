<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['parent_id', 'code', 'name', 'description', 'is_active', 'requires_maintenance'])]
class Category extends Model
{
    protected $table = 'items';

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'requires_maintenance' => 'boolean',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function assets(): HasMany
    {
        return $this->hasMany(Asset::class);
    }

    public function consumableItems(): HasMany
    {
        return $this->hasMany(ConsumableItem::class, 'item_id');
    }
}
