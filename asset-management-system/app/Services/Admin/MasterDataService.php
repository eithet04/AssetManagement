<?php

namespace App\Services\Admin;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Shared business logic for Master Data entities: name normalization,
 * duplicate detection, unique code generation, and safe deactivation.
 */
class MasterDataService
{
    public function normalize(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
    }

    public function cleanName(string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    }

    /**
     * Validate normalized uniqueness and return [cleanName, normalizedName].
     *
     * @param  class-string<Model>  $modelClass
     * @return array{0: string, 1: string}
     */
    public function ensureUniqueNormalizedName(
        string $modelClass,
        string $rawName,
        string $emptyMessage,
        string $duplicateMessage,
        ?int $ignoreId = null,
    ): array {
        $name = $this->cleanName($rawName);
        $normalized = $this->normalize($name);

        if ($normalized === '') {
            throw ValidationException::withMessages(['name' => $emptyMessage]);
        }

        $exists = $modelClass::query()
            ->where('normalized_name', $normalized)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages(['name' => $duplicateMessage]);
        }

        return [$name, $normalized];
    }

    /**
     * Generate a unique slug/code for a master data record.
     *
     * @param  class-string<Model>  $modelClass
     */
    public function uniqueCode(
        string $modelClass,
        string $name,
        string $fallback,
        string $separator = '_',
        bool $uppercase = false,
    ): string {
        $slug = Str::slug($name, $separator);
        $base = $slug !== '' ? ($uppercase ? Str::upper($slug) : $slug) : $fallback;
        $code = $base;
        $suffix = 2;

        while ($modelClass::query()->where('code', $code)->exists()) {
            $code = $base.$separator.$suffix++;
        }

        return $code;
    }

    public function assertCanDeactivate(?string $blockingReason, string $field = 'is_active'): void
    {
        if ($blockingReason !== null) {
            throw ValidationException::withMessages([$field => $blockingReason]);
        }
    }
}
