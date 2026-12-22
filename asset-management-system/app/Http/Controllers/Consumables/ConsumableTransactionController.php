<?php

namespace App\Http\Controllers\Consumables;

use App\Actions\Consumables\LinkConsumablePurchase;
use App\Http\Controllers\Controller;
use App\Models\ConsumableItem;
use App\Models\ConsumableTransaction;
use App\Models\Employee;
use App\Models\Location;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConsumableTransactionController extends Controller
{
    private const MANAGERS = [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER];

    public function store(Request $request, ConsumableItem $consumable): RedirectResponse
    {
        abort_unless(in_array($request->user()->role?->slug, self::MANAGERS, true), 403);

        $data = $request->validate([
            'type' => ['required', Rule::in(['in', 'out', 'adjustment'])],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000000'],
            'direction' => ['required_if:type,adjustment', 'nullable', Rule::in(['increase', 'decrease'])],
            'purchase_record_id' => ['nullable', 'integer', 'exists:asset_purchase_records,id'],
            'unit_cost' => [Rule::requiredIf($request->input('type') === 'in' && ! $request->filled('purchase_record_id')), 'nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'supplier' => [Rule::requiredIf($request->input('type') === 'in' && ! $request->filled('purchase_record_id')), 'nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'storage_location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'recipient_type' => ['required_if:type,out', 'nullable', Rule::in(['employee', 'location'])],
            'recipient_employee_id' => ['required_if:recipient_type,employee', 'nullable', 'integer', 'exists:employees,id'],
            'recipient_location_id' => ['required_if:recipient_type,location', 'nullable', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'recipient_manager_user_id' => ['required_if:recipient_type,location', 'nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'purpose' => ['required_if:type,out', 'nullable', 'string', 'max:255'],
            'reason' => ['required_if:type,adjustment', 'nullable', Rule::in(['damaged', 'lost', 'count_correction', 'expired', 'other'])],
            'notes' => ['nullable', 'string', 'max:5000'],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'],
        ]);

        DB::transaction(function () use ($data, $consumable, $request): void {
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
                $purchase = app(LinkConsumablePurchase::class)->handle($item, $data, $request->user()->id);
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
                    (($previous * (float) $cost) + ($quantity * $receivedCost)) / $new, 2, '.', ''
                );
            }

            $item->update([
                'current_stock' => $new,
                'unit_cost' => $cost,
                'storage_location_id' => $data['type'] === 'in' ? ($data['storage_location_id'] ?? $item->storage_location_id) : $item->storage_location_id,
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
                'recorded_by_user_id' => $request->user()->id,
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
        }, 3);

        return back()->with('status', $data['type'] === 'out' ? 'Items given out and the recipient notified.' : 'Stock transaction recorded.');
    }
}
