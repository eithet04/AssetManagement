<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Configurable maintenance problem types (e.g. Hardware, Calibration, Electrical, Engine Fault).
 */
#[Fillable(['code', 'name', 'normalized_name', 'description', 'is_active'])]
class MaintenanceProblemType extends Model
{
    public static function normalize(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function maintenanceRecords(): HasMany
    {
        return $this->hasMany(MaintenanceRecord::class, 'problem_type', 'code');
    }

    /**
     * Active problem types as a [code => name] map for select dropdowns.
     *
     * @return array<string, string>
     */
    public static function activeOptions(): array
    {
        return self::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->pluck('name', 'code')
            ->all();
    }

    /**
     * Resolve a human-friendly label for a stored problem_type code.
     */
    public static function labelFor(?string $code): ?string
    {
        if ($code === null || trim($code) === '') {
            return null;
        }

        $name = self::query()->where('code', $code)->value('name');
        if ($name !== null) {
            return (string) $name;
        }

        return MaintenanceRecord::PROBLEM_TYPES[$code] ?? Str::headline($code);
    }
}
