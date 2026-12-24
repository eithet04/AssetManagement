<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['asset_id', 'requested_by_user_id', 'reviewed_by_user_id', 'performed_by_user_id', 'reason', 'disposal_reason_id', 'remarks', 'method', 'disposal_method_id', 'status', 'reviewer_remarks', 'disposed_at', 'reviewed_at'])]
class AssetDisposal extends Model
{
    use SoftDeletes;

    protected function casts(): array
    {
        return ['disposed_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }

    public function disposalReason(): BelongsTo
    {
        return $this->belongsTo(DisposalReason::class);
    }

    public function getReasonLabelAttribute(): string
    {
        if ($this->disposalReason?->name) {
            return $this->disposalReason->name;
        }

        return $this->reason ?: '—';
    }

    public function disposalMethod(): BelongsTo
    {
        return $this->belongsTo(DisposalMethod::class);
    }

    public function getMethodLabelAttribute(): string
    {
        if ($this->disposalMethod?->name) {
            return $this->disposalMethod->name;
        }

        return $this->method ? ucfirst($this->method) : '—';
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function performedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'performed_by_user_id');
    }
}
