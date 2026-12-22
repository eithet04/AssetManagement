<?php

namespace App\Http\Controllers\Consumables;

use App\Http\Controllers\Controller;
use App\Models\CompanySetting;
use App\Models\ConsumableItem;
use App\Models\ConsumableTransaction;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ConsumableReportController extends Controller
{
    private const VIEWERS = [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER, User::ROLE_FINANCE_OFFICER];

    public function __invoke(Request $request): View
    {
        abort_unless(in_array($request->user()->role?->slug, self::VIEWERS, true), 403);

        $filters = $request->validate([
            'report' => ['nullable', Rule::in(['stock', 'in', 'out', 'low', 'adjustment', 'usage', 'value'])],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date', 'after_or_equal:from'],
            'export' => ['nullable', Rule::in(['pdf'])],
        ]);
        $report = $filters['report'] ?? 'stock';

        if (in_array($report, ['stock', 'low', 'value'], true)) {
            $query = ConsumableItem::query()->with(['masterItem', 'category', 'brand', 'storageLocation'])->orderBy('name');
            if ($report === 'low') {
                $query->whereColumn('current_stock', '<=', 'minimum_stock');
            }
            $rows = $query->get()->map(fn (ConsumableItem $item) => [
                $item->name, $item->category?->name, $item->brand?->name, $item->current_stock,
                $item->minimum_stock, $item->stockStatus(), $item->unit_of_measure,
                $item->storageLocation?->name, $item->unit_cost,
                $item->unit_cost === null ? null : $item->current_stock * (float) $item->unit_cost,
            ]);
            $headers = ['Item', 'Category', 'Brand', 'Stock', 'Minimum', 'Status', 'Unit', 'Storage location', 'Unit cost', 'Known stock value'];
        } else {
            $query = ConsumableTransaction::query()
                ->with(['item', 'recordedBy', 'recipientEmployee', 'recipientLocation', 'recipientManager'])
                ->orderByDesc('occurred_at');
            $query->where('type', $report === 'usage' ? 'out' : $report);
            if (filled($filters['from'] ?? null)) {
                $query->whereDate('occurred_at', '>=', $filters['from']);
            }
            if (filled($filters['to'] ?? null)) {
                $query->whereDate('occurred_at', '<=', $filters['to']);
            }
            $rows = $query->get()->map(fn (ConsumableTransaction $tx) => [
                $tx->occurred_at->format('Y-m-d H:i'), $tx->item?->name, $tx->type,
                $tx->quantity_change, $tx->previous_stock, $tx->new_stock, $tx->unit_cost,
                $tx->supplier, $tx->reference,
                $tx->recipientEmployee ? trim($tx->recipientEmployee->first_name.' '.$tx->recipientEmployee->last_name) : $tx->recipientLocation?->name,
                $tx->purpose, $tx->reason, $tx->recordedBy?->name, $tx->recipientManager?->name,
            ]);
            $headers = ['Date', 'Item', 'Type', 'Change', 'Previous', 'New', 'Unit cost', 'Supplier', 'Reference', 'Recipient', 'Purpose', 'Reason', 'Recorded by', 'Notified manager'];
        }

        $currency = CompanySetting::query()->value('currency') ?: 'USD';

        return view(
            ($filters['export'] ?? null) === 'pdf' ? 'operations.consumables.reports-pdf' : 'operations.consumables.reports',
            compact('headers', 'rows', 'filters', 'report', 'currency'),
        );
    }
}
