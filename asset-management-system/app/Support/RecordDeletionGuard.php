<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetPurchaseRecord;
use App\Models\AssetRequest;
use App\Models\AssetReturn;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\ConsumableTransaction;
use App\Models\Department;
use App\Models\DisposalMethod;
use App\Models\DisposalReason;
use App\Models\JobTitle;
use App\Models\Location;
use App\Models\MaintenanceProblemType;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;

/**
 * Centralized referential-integrity guard that prevents deleting or deactivating
 * records that are currently referenced elsewhere in the system.
 */
final class RecordDeletionGuard
{
    public static function categoryBlockingReason(Category $category): ?string
    {
        $usedBy = [];

        if ($category->assets()->exists()) {
            $usedBy[] = 'assets';
        }
        if ($category->consumableItems()->exists()) {
            $usedBy[] = 'consumable items';
        }
        if (AssetPurchaseRecord::query()->whereHas('catalogItem', fn ($q) => $q->where('category_id', $category->id))->exists()) {
            $usedBy[] = 'purchase records';
        }
        if (AssetRequest::query()->where('category_id', $category->id)->exists()) {
            $usedBy[] = 'asset requests';
        }
        if ($category->children()->exists()) {
            $usedBy[] = 'sub-items';
        }

        return self::formatMessage('item', $usedBy);
    }

    public static function brandBlockingReason(Brand $brand): ?string
    {
        $usedBy = [];

        if ($brand->assets()->exists()) {
            $usedBy[] = 'assets';
        }
        if ($brand->purchaseItems()->exists()) {
            $usedBy[] = 'purchase records';
        }
        if ($brand->consumableItems()->exists()) {
            $usedBy[] = 'consumable items';
        }

        return self::formatMessage('brand', $usedBy);
    }

    public static function supplierBlockingReason(Supplier $supplier): ?string
    {
        if ($supplier->purchaseMasters()->exists()) {
            return self::formatMessage('supplier', ['purchase records']);
        }

        return null;
    }

    public static function disposalMethodBlockingReason(DisposalMethod $method): ?string
    {
        if ($method->disposals()->exists()) {
            return self::formatMessage('disposal method', ['disposal records']);
        }

        return null;
    }

    public static function disposalReasonBlockingReason(DisposalReason $reason): ?string
    {
        if ($reason->disposals()->exists()) {
            return self::formatMessage('disposal reason', ['disposal records']);
        }

        return null;
    }

    public static function problemTypeBlockingReason(MaintenanceProblemType $problemType): ?string
    {
        if ($problemType->maintenanceRecords()->exists()) {
            return self::formatMessage('problem type', ['maintenance records']);
        }

        return null;
    }

    public static function jobTitleBlockingReason(JobTitle $jobTitle): ?string
    {
        if ($jobTitle->employees()->exists()) {
            return self::formatMessage('job title', ['employees']);
        }

        return null;
    }

    public static function departmentBlockingReason(Department $department): ?string
    {
        $usedBy = [];

        if ($department->employees()->exists()) {
            $usedBy[] = 'employees';
        }
        if ($department->locations()->exists()) {
            $usedBy[] = 'locations';
        }
        if (AssetRequest::query()->where('department_id', $department->id)->exists()) {
            $usedBy[] = 'asset requests';
        }

        return self::formatMessage('department', $usedBy);
    }

    public static function locationBlockingReason(Location $location): ?string
    {
        $usedBy = [];

        if ($location->assets()->exists()) {
            $usedBy[] = 'assets';
        }
        if ($location->assetAssignments()->exists()) {
            $usedBy[] = 'asset assignments';
        }
        if ($location->employees()->exists()) {
            $usedBy[] = 'employees';
        }
        if ($location->storedConsumables()->exists()) {
            $usedBy[] = 'consumable items';
        }
        if ($location->children()->exists()) {
            $usedBy[] = 'sub-locations';
        }
        if (AssetReturn::query()->where('return_location_id', $location->id)->exists()) {
            $usedBy[] = 'asset returns';
        }
        if (ConsumableTransaction::query()
            ->where('storage_location_id', $location->id)
            ->orWhere('recipient_location_id', $location->id)
            ->exists()) {
            $usedBy[] = 'consumable transactions';
        }

        return self::formatMessage('location', $usedBy);
    }

    public static function consumableItemBlockingReason(ConsumableItem $item): ?string
    {
        $usedBy = [];

        if ($item->current_stock > 0) {
            $usedBy[] = 'remaining stock on hand';
        }
        if ($item->transactions()->exists()) {
            $usedBy[] = 'stock transactions';
        }

        return self::formatMessage('consumable item', $usedBy);
    }

    public static function roleBlockingReason(Role $role): ?string
    {
        if ($role->is_system) {
            return 'Built-in system roles cannot be deleted. You can still customize their permissions.';
        }

        if ($role->users()->exists()) {
            return self::formatMessage('role', ['employees']);
        }

        return null;
    }

    public static function userBlockingReason(User $user): ?string
    {
        $usedBy = [];

        if (Asset::query()->whereHas('currentEmployee', fn ($q) => $q->where('user_id', $user->id))->exists()) {
            $usedBy[] = 'assigned assets';
        }
        if (AssetAssignment::query()->whereHas('employee', fn ($q) => $q->where('user_id', $user->id))->whereNull('closed_at')->exists()) {
            $usedBy[] = 'open asset assignments';
        }
        if (AssetRequest::query()->where('requester_user_id', $user->id)->where('status', 'pending')->exists()) {
            $usedBy[] = 'pending asset requests';
        }
        if (MaintenanceRecord::query()->open()->where(fn ($q) => $q->where('created_by_user_id', $user->id)->orWhere('assigned_to_user_id', $user->id))->exists()) {
            $usedBy[] = 'open maintenance records';
        }

        return self::formatMessage('employee account', $usedBy);
    }

    /**
     * @param  list<string>  $usedBy
     */
    private static function formatMessage(string $entityLabel, array $usedBy): ?string
    {
        if ($usedBy === []) {
            return null;
        }

        $list = count($usedBy) === 1
            ? $usedBy[0]
            : implode(', ', array_slice($usedBy, 0, -1)).' and '.end($usedBy);

        return "This {$entityLabel} is in use by existing {$list} and cannot be deleted or deactivated.";
    }
}
