<?php

namespace App\Services\Assets;

use App\Models\Asset;
use App\Models\MaintenanceHistory;
use App\Models\User;
use App\Support\ActivityText;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Builds the unified chronological lifecycle timeline for a single asset.
 */
class AssetLifecycleService
{
    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $queryParams
     * @return array{asset: Asset, events: LengthAwarePaginator, types: Collection<int, string>, users: Collection<int, User>}
     */
    public function buildTimeline(Asset $asset, array $filters, string $path, array $queryParams): array
    {
        $asset->load(['brandMaster', 'location', 'currentEmployee.user', 'currentAssignment.employee.user', 'currentAssignment.location', 'purchaseRecord.purchaseMaster']);

        $statusRows = $asset->statusHistories()->with('changedBy')->get();
        $statusTimes = $statusRows->pluck('changed_at')->map(fn ($date) => $date?->format('Y-m-d H:i:s'))->filter()->all();
        $assignments = $asset->assignments()->with([
            'asset', 'employee.user', 'location', 'assignedBy', 'previousAssignment.employee.user', 'previousAssignment.location',
        ])->orderBy('assigned_at')->orderBy('id')->get();

        $events = $asset->activities()->with('user')->get()
            ->reject(fn ($row) => in_array($row->action_type, ['assigned', 'transferred'], true)
                && $assignments->contains(fn ($assignment) => ($assignment->source_action === 'TRANSFER' ? 'transferred' : 'assigned') === $row->action_type
                    && (($row->reference_type === 'asset_assignments' && $row->reference_id === $assignment->id)
                        || (int) ($row->details['assignment_id'] ?? 0) === $assignment->id
                        || $assignment->assigned_at->equalTo($row->occurred_at))))
            ->reject(fn ($row) => $row->action_type === 'status_changed' && in_array($row->occurred_at?->format('Y-m-d H:i:s'), $statusTimes, true))
            ->map(fn ($row) => [
                'key' => 'activity-'.$row->id,
                'type' => $row->action_type,
                'title' => str($row->action_type)->replace('_', ' ')->title()->toString(),
                'date' => $row->occurred_at,
                'description' => ActivityText::description($row->description, $row->details),
                'details' => ActivityText::details($row->details),
                'user_id' => $row->performed_by_user_id,
                'user' => $row->user?->name ?? 'System',
                'status' => $row->new_status,
            ])->all();

        if ($asset->created_at) {
            $events[] = [
                'key' => 'registration-'.$asset->id, 'type' => 'registered', 'title' => 'Asset registered',
                'date' => $asset->created_at, 'description' => 'Registered '.$asset->asset_code.'.',
                'details' => ['Derived from asset creation details and the audit log'],
                'user_id' => $asset->created_by, 'user' => $asset->createdBy?->name ?? 'System', 'status' => null,
            ];
        }

        foreach ($assignments as $assignment) {
            $isTransfer = $assignment->source_action === 'TRANSFER';
            $events[] = [
                'key' => 'assignment-'.$assignment->id, 'sequence' => $assignment->id,
                'type' => $isTransfer ? 'transferred' : 'assigned',
                'title' => $isTransfer ? 'Asset transferred' : 'Initial asset assignment',
                'date' => $assignment->assigned_at,
                'description' => $assignment->historyDescription(),
                'details' => array_values(array_filter([
                    'Source action: '.$assignment->source_action,
                    $assignment->closed_at ? 'Assignment closed: '.$assignment->closed_at->format('M j, Y') : 'Active assignment',
                    $assignment->transfer_reason ? 'Reason: '.$assignment->transfer_reason : null,
                ])),
                'user_id' => $assignment->assigned_by_user_id,
                'user' => $assignment->assignedBy?->name ?? 'System', 'status' => 'assigned',
            ];
        }

        foreach ($statusRows as $row) {
            $events[] = [
                'key' => 'status-'.$row->id, 'type' => 'status_changed', 'title' => 'Status / condition changed',
                'date' => $row->changed_at, 'description' => $row->remarks,
                'details' => [trim(($row->old_status ?? '—').' / '.($row->old_condition ?? '—')).' → '.trim($row->new_status.' / '.($row->new_condition ?? '—'))],
                'user_id' => $row->changed_by_user_id, 'user' => $row->changedBy?->name ?? 'System', 'status' => $row->new_status,
            ];
        }

        foreach (MaintenanceHistory::query()->where('asset_id', $asset->id)->with('performedBy')->get() as $row) {
            $events[] = [
                'key' => 'maintenance-'.$row->id, 'type' => 'maintenance_'.$row->action,
                'title' => str($row->action)->replace('_', ' ')->title()->toString(),
                'date' => $row->occurred_at, 'description' => $row->remarks,
                'details' => ['Maintenance #'.$row->maintenance_record_id, ($row->previous_status ?? '—').' → '.($row->new_status ?? '—')],
                'user_id' => $row->performed_by_user_id, 'user' => $row->performedBy?->name ?? 'System', 'status' => $row->new_status,
            ];
        }

        if ($master = $asset->purchaseRecord?->purchaseMaster) {
            $events[] = [
                'key' => 'purchase-'.$master->id, 'type' => 'purchased', 'title' => 'Asset purchased',
                'date' => $master->received_at, 'description' => $asset->purchaseRecord->itemLabel().' · '.$master->supplier,
                'details' => array_filter([$master->purchase_order_reference ? 'Voucher '.$master->purchase_order_reference : null]),
                'user_id' => $master->recorded_by_user_id, 'user' => $master->recordedBy?->name ?? 'System', 'status' => null,
            ];
        }

        $allEvents = collect($events);
        $types = $allEvents->pluck('type')->unique()->sort()->values();
        $users = User::query()->whereIn('id', $allEvents->pluck('user_id')->filter()->unique())->orderBy('name')->get();

        $filtered = $allEvents->filter(function (array $event) use ($filters): bool {
            $date = $event['date'];

            return (! isset($filters['type']) || $event['type'] === $filters['type'])
                && (! isset($filters['from']) || $date?->toDateString() >= $filters['from'])
                && (! isset($filters['to']) || $date?->toDateString() <= $filters['to'])
                && (! isset($filters['user_id']) || (int) $event['user_id'] === (int) $filters['user_id'])
                && (! isset($filters['status']) || $event['status'] === $filters['status']);
        })->sortBy([['date', 'desc'], ['sequence', 'desc'], ['key', 'desc']])->values();

        $page = LengthAwarePaginator::resolveCurrentPage();
        $paginated = new LengthAwarePaginator($filtered->forPage($page, 20)->values(), $filtered->count(), 20, $page, [
            'path' => $path,
            'query' => $queryParams,
        ]);

        return [
            'asset' => $asset,
            'events' => $paginated,
            'types' => $types,
            'users' => $users,
        ];
    }
}
