<?php

namespace App\Services\Consumables;

use App\Models\ConsumableItem;
use App\Models\ConsumableTransaction;
use Illuminate\Support\Collection;

/**
 * Builds stock balance and transaction report datasets for Consumables (Web & PDF).
 */
class ConsumableReportService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return array{headers: list<string>, rows: Collection<int, list<mixed>>}
     */
    public function build(string $report, array $filters): array
    {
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

            return [
                'headers' => ['Consumable', 'Item', 'Brand', 'Stock', 'Minimum', 'Status', 'Unit', 'Storage location', 'Unit cost', 'Known stock value'],
                'rows' => $rows,
            ];
        }

        $query = ConsumableTransaction::query()
            ->with(['item', 'recordedBy', 'recipientEmployee', 'recipientLocation', 'recipientManager'])
            ->where('type', $report === 'usage' ? 'out' : $report)
            ->orderByDesc('occurred_at');

        if (filled($filters['from'] ?? null)) {
            $query->whereDate('occurred_at', '>=', $filters['from']);
        }
        if (filled($filters['to'] ?? null)) {
            $query->whereDate('occurred_at', '<=', $filters['to']);
        }

        $rows = $query->get()->map(fn (ConsumableTransaction $tx) => [
            $tx->occurred_at->format('M j, Y'), $tx->item?->name, $tx->type,
            $tx->quantity_change, $tx->previous_stock, $tx->new_stock, $tx->unit_cost,
            $tx->supplier, $tx->reference,
            $tx->recipientEmployee ? trim($tx->recipientEmployee->first_name.' '.$tx->recipientEmployee->last_name) : $tx->recipientLocation?->name,
            $tx->purpose, $tx->reason, $tx->recordedBy?->name, $tx->recipientManager?->name,
        ]);

        return [
            'headers' => ['Date', 'Item', 'Type', 'Change', 'Previous', 'New', 'Unit cost', 'Supplier', 'Reference', 'Recipient', 'Purpose', 'Reason', 'Recorded by', 'Notified manager'],
            'rows' => $rows,
        ];
    }
}
