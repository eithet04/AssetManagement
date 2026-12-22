<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Validation\ValidationException;

#[Fillable([
    'asset_id',
    'previous_assignment_id',
    'source_action',
    'transfer_reason',
    'employee_id',
    'assignment_type',
    'location_id',
    'assigned_by_user_id',
    'assigned_at',
    'closed_at',
    'remarks',
])]
class AssetAssignment extends Model
{
    use SoftDeletes;

    protected static function booted(): void
    {
        static::saving(function (self $assignment): void {
            $type = strtolower($assignment->assignment_type ?? ($assignment->employee_id ? 'employee' : 'location'));
            $assignment->assignment_type = $type;
            if (! in_array($type, ['employee', 'location'], true)
                || ($type === 'employee' && (! $assignment->employee_id || $assignment->location_id))
                || ($type === 'location' && (! $assignment->location_id || $assignment->employee_id))) {
                throw ValidationException::withMessages([
                    'assignment_type' => 'Select exactly one holder: an employee or a location.',
                ]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'assigned_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function holderLabel(): string
    {
        if ($this->assignment_type === 'location') {
            return $this->location?->name ?? 'Former location';
        }

        return $this->employee?->user?->name
            ?? trim(($this->employee?->first_name ?? '').' '.($this->employee?->last_name ?? '')) ?: 'Former employee';
    }

    public function historyDescription(): string
    {
        $assetCode = $this->asset?->asset_code ?? 'asset';
        if ($this->source_action === 'TRANSFER') {
            return 'Transferred '.$assetCode.' from '.($this->previousAssignment?->holderLabel() ?? 'Unassigned').' to '.$this->holderLabel().'.';
        }

        return 'Assigned '.$assetCode.' to '.$this->holderLabel().'.';
    }

    public function nextAssignments(): HasMany
    {
        return $this->hasMany(self::class, 'previous_assignment_id');
    }

    public function previousAssignment(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_assignment_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function getDepartmentAttribute(): ?Department
    {
        return $this->employee_id ? $this->employee?->department : $this->location?->department;
    }

    public function getDepartmentIdAttribute(): ?int
    {
        return $this->department?->id;
    }

    public function scopeForDepartment(Builder $query, int $id): Builder
    {
        return $query->where(fn ($holder) => $holder
            ->whereHas('employee', fn ($employee) => $employee->where('department_id', $id))
            ->orWhereHas('location', fn ($location) => $location->where('department_id', $id)));
    }

    /** A reporting projection; department is derived from holder masters, never stored here. */
    public static function withHolderDepartment(): Builder
    {
        return static::query()->select('asset_assignments.*')->selectRaw(
            'COALESCE((SELECT department_id FROM employees WHERE employees.id = asset_assignments.employee_id), (SELECT department_id FROM locations WHERE locations.id = asset_assignments.location_id)) AS department_id'
        );
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }

    public function assetReturn(): HasOne
    {
        return $this->hasOne(AssetReturn::class);
    }
}
