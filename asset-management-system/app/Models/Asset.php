<?php

namespace App\Models;

use App\Models\Concerns\HasCatalogDescription;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'category_id',
    'location_id',
    'purchase_record_id',
    'current_employee_id',
    'created_by',
    'updated_by',
    'asset_code',
    'name',
    'brand',
    'brand_id',
    'model',
    'catalog_item_id',
    'serial_number',
    'purchase_date',
    'purchase_cost',
    'condition',
    'status',
    'description',
])]
class Asset extends Model
{
    use HasCatalogDescription;

    protected $with = ['catalogItem.brand'];

    public const STATUSES = ['available', 'assigned', 'disposed'];

    public const DISPLAY_STATUSES = ['available', 'assigned', 'damaged', 'under_maintenance', 'disposed'];

    public const CONDITIONS = ['good', 'fair', 'damaged', 'under_maintenance'];

    public const ASSIGNABLE_CONDITIONS = ['good', 'fair'];

    protected static function booted(): void
    {
        static::saving(function (self $asset): void {
            $asset->resolveCatalogDescription();
            $status = $asset->status ?? 'available';
            $condition = $asset->condition ?? 'good';
            $errors = [];
            if (! in_array($status, self::STATUSES, true)) {
                $errors['status'] = 'Select Available, Assigned, or Disposed.';
            }
            if (! in_array($condition, self::CONDITIONS, true)) {
                $errors['condition'] = 'Select Good, Fair, Damaged, or Under maintenance.';
            }
            if ($status === 'available' && ($asset->current_employee_id || ($asset->exists && $asset->assignments()->whereNull('closed_at')->exists()))) {
                $errors['status'] = 'Close the active assignment before making this asset Available.';
            }
            if ($status === 'disposed' && $asset->current_employee_id) {
                $errors['status'] = 'Return the asset before disposal.';
            }
            if ($errors) {
                throw ValidationException::withMessages($errors);
            }
        });
    }

    public const DISPLAY_STATUS_SQL = "CASE WHEN status = 'available' AND condition IN ('damaged', 'under_maintenance') THEN condition ELSE status END";

    public function getDisplayStatusAttribute(): string
    {
        return $this->status === 'available' && in_array($this->condition, ['damaged', 'under_maintenance'], true)
            ? $this->condition : $this->status;
    }

    public function scopeAvailable(Builder $query): Builder
    {
        return $query->where('status', 'available')->whereIn('condition', self::ASSIGNABLE_CONDITIONS);
    }

    public function scopeFilterStatus(Builder $query, string $status): Builder
    {
        return match ($status) {
            'available' => $query->available(),
            'damaged', 'under_maintenance' => $query->where('status', 'available')->where('condition', $status),
            default => $query->where('status', $status),
        };
    }

    public static function displayStatusCounts(?Builder $query = null): Collection
    {
        return ($query ?? static::query())->selectRaw(self::DISPLAY_STATUS_SQL.' AS display_status, COUNT(*) AS total')
            ->groupByRaw(self::DISPLAY_STATUS_SQL)->pluck('total', 'display_status');
    }

    public function scopeAssignable(Builder $query): Builder
    {
        return $query->where('status', 'available')->whereIn('condition', self::ASSIGNABLE_CONDITIONS)
            ->whereNull('current_employee_id')
            ->whereDoesntHave('assignments', fn (Builder $assignment) => $assignment->whereNull('closed_at'))
            ->whereDoesntHave('maintenanceRecords', fn (Builder $record) => $record->open());
    }

    public function canReceiveAssignment(): bool
    {
        return in_array($this->condition, self::ASSIGNABLE_CONDITIONS, true)
            && ! $this->maintenanceRecords()->open()->exists();
    }

    protected function casts(): array
    {
        return [
            'purchase_date' => 'date',
            'purchase_cost' => 'decimal:2',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function catalogItem(): BelongsTo
    {
        return $this->belongsTo(CatalogItem::class);
    }

    public function brandMaster(): HasOneThrough
    {
        return $this->hasOneThrough(Brand::class, CatalogItem::class, 'id', 'id', 'catalog_item_id', 'brand_id');
    }

    public function scopeForDepartment(Builder $query, int $departmentId): Builder
    {
        $latestAssignmentId = AssetAssignment::query()
            ->select('asset_assignments.id')
            ->whereColumn('asset_assignments.asset_id', 'assets.id')
            ->orderByDesc('asset_assignments.assigned_at')
            ->orderByDesc('asset_assignments.id')
            ->limit(1);

        return $query->where(function (Builder $scope) use ($departmentId, $latestAssignmentId): void {
            $scope->where(function (Builder $assigned) use ($departmentId): void {
                $assigned->whereNotNull('assets.current_employee_id')
                    ->whereHas('currentEmployee', fn (Builder $employee) => $employee->where('department_id', $departmentId));
            })->orWhere(function (Builder $unassigned) use ($departmentId, $latestAssignmentId): void {
                $unassigned->whereNull('assets.current_employee_id')
                    ->whereHas('assignments', fn (Builder $assignment) => $assignment
                        ->forDepartment($departmentId)
                        ->whereIn('asset_assignments.id', $latestAssignmentId));
            });
        });
    }

    /**
     * Scope assets belonging to Items flagged as requiring maintenance/inspection.
     */
    public function scopeMaintainable(Builder $query): Builder
    {
        return $query->whereHas('category', fn (Builder $category) => $category
            ->where('requires_maintenance', true));
    }

    /**
     * Whether this asset's Item is flagged as eligible for technical maintenance/inspection.
     */
    public function isMaintainable(): bool
    {
        return (bool) ($this->category?->requires_maintenance ?? false);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function currentEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'current_employee_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(AssetAssignment::class);
    }

    public function currentAssignment(): HasOne
    {
        return $this->hasOne(AssetAssignment::class)->whereNull('closed_at')->latestOfMany();
    }

    public function returns(): HasMany
    {
        return $this->hasMany(AssetReturn::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(AssetAssignment::class)->where('source_action', 'TRANSFER');
    }

    public function statusHistories(): HasMany
    {
        return $this->hasMany(AssetStatusHistory::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(AssetActivity::class);
    }

    public function requests(): HasMany
    {
        return $this->hasMany(AssetRequest::class, 'fulfilled_asset_id');
    }

    /** The purchase this asset was registered from (Phase 10), if any. */
    public function purchaseRecord(): BelongsTo
    {
        return $this->belongsTo(AssetPurchaseRecord::class, 'purchase_record_id')->withTrashed();
    }

    public function verificationItems(): HasMany
    {
        return $this->hasMany(AssetVerificationItem::class);
    }

    public function disposals(): HasMany
    {
        return $this->hasMany(AssetDisposal::class);
    }

    public function maintenanceRecords(): HasMany
    {
        return $this->hasMany(MaintenanceRecord::class);
    }
}
