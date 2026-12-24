<?php

namespace App\Services\Consumables;

use App\Actions\Consumables\LinkConsumablePurchase;
use App\Models\ConsumableItem;
use App\Models\ConsumableTransaction;
use App\Models\Employee;
use App\Models\Location;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use App\Support\RecordDeletionGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Business logic for consumable inventory items and stock-in/out/adjustment transactions.
 */
class ConsumableInventoryService
{
    public function __construct(private readonly LinkConsumablePurchase $linkPurchase) {}

    /**
     * @param  array<string, mixed>  $validated
     */
    public function createItem(array $validated): ConsumableItem
    {
        return ConsumableItem::query()->create([
            ...$validated,
            'current_stock' => 0,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function updateItem(ConsumableItem $consumable, array $validated): void
    {
        if ($consumable->transactions()->exists()) {
            foreach (['item_id', 'brand_id', 'unit_of_measure'] as $field) {
                if (array_key_exists($field, $validated) && (string) ($validated[$field] ?? '') !== (string) ($consumable->{$field} ?? '')) {
                    throw ValidationException::withMessages([
                        $field => 'An item with stock history must retain its Item, brand, and unit. Create another inventory entry.',
                    ]);
                }
            }
        }

        $consumable->update($validated);
    }

    public function toggleStatus(ConsumableItem $consumable): bool
    {
        if ($consumable->is_active && ($reason = RecordDeletionGuard::consumableItemBlockingReason($consumable))) {
            throw ValidationException::withMessages(['is_active' => $reason]);
        }

        $consumable->update(['is_active' => ! $consumable->is_active]);

        return $consumable->is_active;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordTransaction(ConsumableItem $consumable, array $data, User $actor): ConsumableTransaction
    {
        return DB::transaction(function () use ($data, $consumable, $actor): ConsumableTransaction {
            $item = ConsumableItem::query()->lockForUpdate()->findOrFail($consumable->id);
            if (! $item->is_active) {
                throw ValidationException::withMessages(['type' => 'Activate this item before changing stock.']);
            }

            $employee = $data['type'] === 'out' && ($data['recipient_type'] ?? null) === 'employee'
                ? Employee::query()->with('user')->findOrFail($data['recipient_employee_id']) : null;
            if ($employee && ($employee->employment_status !== 'active' || ! $employee->user?->is_active)) {
                throw ValidationException::withMessages(['recipient_employee_id' => 'Choose an active employee with an active account.']);
            }

            $manager = $data['type'] === 'out' && ($data['recipient_type'] ?? null) === 'location'
                ? User::query()->with('role')->findOrFail($data['recipient_manager_user_id']) : null;
            if ($manager && (! $manager->is_active || $manager->role?->slug !== User::ROLE_MANAGER)) {
                throw ValidationException::withMessages(['recipient_manager_user_id' => 'Choose an active Manager.']);
            }

            $purchase = null;
            if ($data['type'] === 'in') {
                $purchase = $this->linkPurchase->handle($item, $data, $actor->id);
                $data['unit_cost'] = $purchase->purchase_cost;
                $data['supplier'] = $purchase->purchaseMaster->supplier;
                $data['reference'] = $purchase->purchaseMaster->purchase_order_reference;
            }

            $quantity = (int) $data['quantity'];
            $change = match ($data['type']) {
                'in' => $quantity,
                'out' => -$quantity,
                default => $data['direction'] === 'increase' ? $quantity : -$quantity,
            };
            $previous = $item->current_stock;
            $new = $previous + $change;

            if ($new < 0) {
                throw ValidationException::withMessages(['quantity' => "Only {$previous} units are available."]);
            }
            if ($new > 4294967295) {
                throw ValidationException::withMessages(['quantity' => 'The resulting quantity exceeds the stock limit.']);
            }

            $cost = $item->unit_cost;
            if ($data['type'] === 'in') {
                $receivedCost = (float) $data['unit_cost'];
                $cost = $previous > 0 && $cost === null ? null : number_format(
                    (($previous * (float) $cost) + ($quantity * $receivedCost)) / $new,
                    2,
                    '.',
                    '',
                );
            }

            $item->update([
                'current_stock' => $new,
                'unit_cost' => $cost,
                'storage_location_id' => $data['type'] === 'in'
                    ? ($data['storage_location_id'] ?? $item->storage_location_id)
                    : $item->storage_location_id,
            ]);

            $transaction = ConsumableTransaction::query()->create([
                'purchase_record_id' => $purchase?->id,
                'consumable_item_id' => $item->id,
                'type' => $data['type'],
                'quantity_change' => $change,
                'previous_stock' => $previous,
                'new_stock' => $new,
                'unit_cost' => $data['type'] === 'in' ? $data['unit_cost'] : $cost,
                'supplier' => $data['type'] === 'in' ? $data['supplier'] : null,
                'reference' => $data['reference'] ?? null,
                'storage_location_id' => $data['type'] === 'in' ? ($data['storage_location_id'] ?? $item->storage_location_id) : null,
                'recipient_employee_id' => $data['type'] === 'out' && $data['recipient_type'] === 'employee' ? $data['recipient_employee_id'] : null,
                'recipient_location_id' => $data['type'] === 'out' && $data['recipient_type'] === 'location' ? $data['recipient_location_id'] : null,
                'recipient_manager_user_id' => $manager?->id,
                'purpose' => $data['type'] === 'out' ? $data['purpose'] : null,
                'reason' => $data['type'] === 'adjustment' ? $data['reason'] : null,
                'notes' => $data['notes'] ?? null,
                'occurred_at' => $data['occurred_at'],
                'recorded_by_user_id' => $actor->id,
            ]);

            if ($employee) {
                $employee->user->notify(new AssetOperationNotification(
                    kind: 'consumable_given_out',
                    title: 'Consumables given to you',
                    message: "{$quantity} {$item->unit_of_measure} of {$item->name} were given to you.",
                    url: route('operations.my-consumables'),
                    details: ['consumable_transaction_id' => $transaction->id, 'consumable_item_id' => $item->id],
                ));
            }

            if ($manager) {
                $location = Location::query()->findOrFail($data['recipient_location_id']);
                $manager->notify(new AssetOperationNotification(
                    kind: 'consumable_location_delivery',
                    title: 'Consumables given to your location',
                    message: "{$quantity} {$item->unit_of_measure} of {$item->name} were given to {$location->name}.",
                    url: route('operations.my-consumables'),
                    details: ['consumable_transaction_id' => $transaction->id, 'consumable_item_id' => $item->id, 'location_id' => $location->id],
                ));
            }

            return $transaction;
        }, 3);
    }
}
