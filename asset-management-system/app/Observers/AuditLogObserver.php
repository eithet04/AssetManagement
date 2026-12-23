<?php

namespace App\Observers;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetPurchaseRecord;
use App\Models\AssetRequest;
use App\Models\AssetReturn;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AuditLogObserver
{
    public function created(Model $model): void
    {
        if ($model instanceof AuditLog) {
            return;
        }
        $logger = app(AuditLogger::class);
        $actor = auth()->user();
        $label = $logger->subjectLabel($model);
        $actorName = $actor?->name ?? 'System';
        $module = $logger->moduleForModel($model);
        $action = 'created';
        $description = "{$actorName} created {$label}.";

        if ($model instanceof Asset) {
            $description = "{$actorName} created asset {$model->asset_code} ({$model->name}).";
        } elseif ($model instanceof AssetPurchaseRecord) {
            $description = "{$actorName} created purchase record PUR-".str_pad((string) $model->getKey(), 3, '0', STR_PAD_LEFT).'.';
        } elseif ($model instanceof AssetRequest) {
            $action = 'submitted';
            $description = "{$actorName} submitted asset request AR-".str_pad((string) $model->getKey(), 3, '0', STR_PAD_LEFT).'.';
        } elseif ($model instanceof MaintenanceRecord) {
            $action = 'submitted';
            $description = "{$actorName} submitted a maintenance request for {$model->asset?->asset_code}.";
        } elseif ($model instanceof AssetAssignment) {
            $action = $model->source_action === 'TRANSFER' ? 'transferred' : 'assigned';
            $description = $model->source_action === 'TRANSFER'
                ? $actorName.' '.lcfirst($model->historyDescription())
                : "{$actorName} assigned asset {$model->asset?->asset_code} to ".$this->employeeName($model).'.';
        } elseif ($model instanceof AssetReturn) {
            $action = 'returned';
            $description = "{$actorName} recorded the return of asset {$model->asset?->asset_code}.";
        } elseif ($model instanceof AssetDisposal) {
            $action = 'created';
            $description = "{$actorName} created a disposal record for {$model->asset?->asset_code}.";
        } elseif ($model instanceof User) {
            $description = "{$actorName} created a user account for {$model->name}.";
        } elseif ($model instanceof Employee) {
            $description = "{$actorName} created an employee profile for ".trim($model->first_name.' '.$model->last_name).'.';
        }

        $logger->record($actor, $module, $action, $description, subject: $model, details: $this->safeSnapshot($model));
    }

    public function updated(Model $model): void
    {
        if ($model instanceof AuditLog) {
            return;
        }
        $logger = app(AuditLogger::class);
        $actor = auth()->user();
        $actorName = $actor?->name ?? 'System';
        $changes = $this->changes($model);
        if ($changes === []) {
            if ($model instanceof User && array_key_exists('password', $model->getChanges())) {
                $logger->record(
                    actor: $actor,
                    module: 'people',
                    action: 'password_changed',
                    description: "{$actorName} changed the password for {$model->name}.",
                    subject: $model,
                );
            }

            return;
        }

        $label = $logger->subjectLabel($model);
        $module = $logger->moduleForModel($model);
        $action = 'updated';
        $description = "{$actorName} updated {$label}.";

        if ($model instanceof Asset && isset($changes['status'])) {
            $action = 'status_changed';
            $description = "{$actorName} changed asset {$model->asset_code} status from {$changes['status']['old']} to {$changes['status']['new']}.";
        } elseif ($model instanceof AssetRequest && isset($changes['status'])) {
            $action = match ($changes['status']['new']) {
                'approved', 'fulfilled' => 'approved',
                'rejected' => 'rejected',
                default => 'reviewed',
            };
            $description = "{$actorName} {$action} asset request AR-".str_pad((string) $model->getKey(), 3, '0', STR_PAD_LEFT).'.';
        } elseif ($model instanceof MaintenanceRecord && isset($changes['status'])) {
            $action = $changes['status']['new'] === 'completed' ? 'completed' : 'status_changed';
            $verb = $action === 'completed' ? 'completed maintenance for' : 'updated maintenance for';
            $description = "{$actorName} {$verb} asset {$model->asset?->asset_code}.";
        } elseif ($model instanceof User && isset($changes['Role'])) {
            $action = 'role_changed';
            $description = "{$actorName} changed the role permission of {$model->name} from {$changes['Role']['old']} to {$changes['Role']['new']}.";
        } elseif ($model instanceof User) {
            $description = "{$actorName} updated the user account for {$model->name}.";
        } elseif ($model instanceof AssetPurchaseRecord) {
            $description = "{$actorName} updated purchase record PUR-".str_pad((string) $model->getKey(), 3, '0', STR_PAD_LEFT).'.';
        }

        $logger->record(
            actor: $actor,
            module: $module,
            action: $action,
            description: $description,
            subject: $model,
            changes: $changes,
            details: ['changed_fields' => array_keys($changes)],
        );
    }

    public function deleted(Model $model): void
    {
        if ($model instanceof AuditLog) {
            return;
        }
        $logger = app(AuditLogger::class);
        $actor = auth()->user();
        $actorName = $actor?->name ?? 'System';
        $label = $logger->subjectLabel($model);
        $subjectText = $model instanceof User ? "user account for {$model->name}" : $label;

        $logger->record(
            actor: $actor,
            module: $logger->moduleForModel($model),
            action: 'deleted',
            description: "{$actorName} deleted {$subjectText}.",
            subject: $model,
            details: $this->safeSnapshot($model),
        );
    }

    /** @return array<string, array{old: mixed, new: mixed}> */
    private function changes(Model $model): array
    {
        $sensitive = ['password', 'remember_token', 'token', 'otp', 'secret'];
        $changes = [];
        foreach ($model->getChanges() as $field => $newValue) {
            if ($field === 'updated_at' || collect($sensitive)->contains(fn (string $name): bool => Str::contains(Str::lower($field), $name))) {
                continue;
            }
            $oldValue = $model->getRawOriginal($field);
            if ($model instanceof User && $field === 'role_id') {
                $oldValue = Role::query()->whereKey($oldValue)->value('name') ?? 'None';
                $newValue = Role::query()->whereKey($newValue)->value('name') ?? 'None';
            }
            if ($model instanceof Employee && $field === 'job_title_id') {
                $oldValue = $oldValue ? (JobTitle::query()->whereKey($oldValue)->value('name') ?? 'None') : 'None';
                $newValue = $newValue ? (JobTitle::query()->whereKey($newValue)->value('name') ?? 'None') : 'None';
            }
            $changes[Str::headline(str_replace('_id', '', $field))] = [
                'old' => $this->displayValue($oldValue),
                'new' => $this->displayValue($newValue),
            ];
        }

        return $changes;
    }

    /** @return array<string, mixed> */
    private function safeSnapshot(Model $model): array
    {
        $values = $model->getAttributes();
        foreach (array_keys($values) as $key) {
            if (collect(['password', 'remember_token', 'token', 'otp', 'secret'])->contains(fn (string $name): bool => Str::contains(Str::lower($key), $name))) {
                unset($values[$key]);
            }
        }

        return $values;
    }

    private function displayValue(mixed $value): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        return method_exists($value, 'toDateTimeString') ? $value->toDateTimeString() : (string) $value;
    }

    private function employeeName(AssetAssignment $assignment): string
    {
        return trim(($assignment->employee?->first_name ?? '').' '.($assignment->employee?->last_name ?? '')) ?: 'an employee';
    }
}
