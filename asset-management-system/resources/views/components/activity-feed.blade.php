@props(['activities'])

{{-- A short list of asset activities. Expects $activities (AssetActivity with asset and user loaded). --}}
@if ($activities->isEmpty())
    <x-empty-state title="No recent activities yet." message="Business activity appears here as assets are assigned, transferred, returned and disposed." icon="history" />
@else
    <ul class="ui-feed ui-feed--activity">
        @foreach ($activities as $activity)
            @php
                [$label, $icon, $tone] = match (true) {
                    $activity->action_type === 'assigned' => ['Assigned', 'assignments', 'primary'],
                    $activity->action_type === 'returned' => ['Returned', 'returns', 'success'],
                    $activity->action_type === 'transferred' => ['Transferred', 'transfers', 'info'],
                    $activity->action_type === 'disposed' => ['Disposed', 'disposals', 'danger'],
                    $activity->action_type === 'registered' => ['Registered', 'assets', 'success'],
                    str_starts_with($activity->action_type, 'maintenance_') => ['Maintenance', 'maintenance', 'warning'],
                    $activity->action_type === 'status_changed' => ['Status changed', 'status', 'warning'],
                    default => [str($activity->action_type)->replace('_', ' ')->title(), 'history', 'neutral'],
                };
            @endphp
            <li class="ui-feed-item ui-tone-{{ $tone }}">
                <span class="ui-feed-marker" aria-hidden="true"><x-icon :name="$icon" /></span>
                <div class="ui-feed-entry">
                    <div class="ui-feed-topline">
                        <span class="ui-feed-label">{{ $label }}</span>
                        <time datetime="{{ $activity->occurred_at?->toDateString() }}">{{ $activity->occurred_at?->format('M j, Y') ?? '—' }}</time>
                    </div>
                    <p class="ui-feed-description">{{ \App\Support\ActivityText::description($activity->description, $activity->details) ?: $label }}</p>
                    <div class="ui-feed-meta">
                        <span class="ui-code">{{ $activity->asset?->asset_code ?? 'Asset activity' }}</span>
                        <span aria-hidden="true">·</span>
                        <span>{{ $activity->user?->name ?? 'System' }}</span>
                    </div>
                </div>
            </li>
        @endforeach
    </ul>
@endif
