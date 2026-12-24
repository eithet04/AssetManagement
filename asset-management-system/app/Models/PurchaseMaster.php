<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['recorded_by_user_id', 'supplier_id', 'supplier', 'purchase_order_reference', 'invoice_path', 'received_at', 'payment_method', 'discount', 'notes', 'status', 'draft_payload'])]
class PurchaseMaster extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return ['received_at' => 'date', 'discount' => 'decimal:2', 'draft_payload' => 'array'];
    }

    public function items(): HasMany
    {
        return $this->hasMany(AssetPurchaseRecord::class, 'purchase_master_id');
    }

    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    public function supplierMaster(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'supplier_id');
    }

    public function total(): float
    {
        $totalCents = $this->items->sum(fn (AssetPurchaseRecord $item): int => (int) round((float) $item->purchase_cost * 100) * (int) $item->quantity);

        return max(0, $totalCents - (int) round((float) $this->discount * 100)) / 100;
    }
}
