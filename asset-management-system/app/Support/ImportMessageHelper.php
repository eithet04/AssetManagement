<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Shared human-friendly validation helpers for all four Excel/CSV importers
 * (Employees, Assets, Purchases, Consumables).
 */
final class ImportMessageHelper
{
    /**
     * Validate a date string strictly in YYYY-MM-DD format and not in the future.
     * Always produces AT MOST ONE clear, actionable message with a concrete example.
     *
     * @return array{date: ?string, error: ?string}
     */
    public static function validateDate(?string $raw, string $fieldLabel, bool $required = false): array
    {
        $value = trim((string) $raw);
        $exampleDate = today()->subMonth()->format('Y-m-d');

        if ($value === '') {
            if ($required) {
                return [
                    'date' => null,
                    'error' => "{$fieldLabel} is required. Use YYYY-MM-DD format (e.g. {$exampleDate}).",
                ];
            }

            return ['date' => null, 'error' => null];
        }

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts)) {
            $suggested = self::suggestIsoDate($value) ?? $exampleDate;

            return [
                'date' => null,
                'error' => "Invalid {$fieldLabel} '{$value}'. Use YYYY-MM-DD format (e.g. {$suggested}).",
            ];
        }

        [, $year, $month, $day] = $parts;
        if (! checkdate((int) $month, (int) $day, (int) $year)) {
            // Detect swapped YYYY-DD-MM like 2026-25-11 and suggest 2026-11-25!
            $suggested = checkdate((int) $day, (int) $month, (int) $year)
                ? "{$year}-{$day}-{$month}"
                : $exampleDate;

            return [
                'date' => null,
                'error' => "Invalid {$fieldLabel} '{$value}'. Use YYYY-MM-DD format (e.g. {$suggested}).",
            ];
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        if (! $parsed || $parsed->format('Y-m-d') !== $value) {
            return [
                'date' => null,
                'error' => "Invalid {$fieldLabel} '{$value}'. Use YYYY-MM-DD format (e.g. {$exampleDate}).",
            ];
        }

        if ($parsed->isAfter(CarbonImmutable::today())) {
            return [
                'date' => null,
                'error' => "{$fieldLabel} '{$value}' cannot be in the future. Enter today (".today()->format('Y-m-d').') or an earlier date.',
            ];
        }

        return ['date' => $parsed->toDateString(), 'error' => null];
    }

    /**
     * Build a clear missing-master-data message with an optional "Similar: ..." suggestion.
     *
     * @param  list<string>  $candidates
     */
    public static function missingMasterMessage(
        string $fieldLabel,
        string $enteredValue,
        string $masterSection,
        array $candidates = [],
    ): string {
        $suggestion = self::closestMatch($enteredValue, $candidates);
        $hint = $suggestion !== null ? " (Similar: {$suggestion})" : '';

        return "{$fieldLabel} '{$enteredValue}' was not found. Add it in {$masterSection} first{$hint}.";
    }

    /**
     * Find the closest matching master data name for typo / near-miss hints.
     *
     * @param  list<string>  $candidates
     */
    public static function closestMatch(string $input, array $candidates): ?string
    {
        $needle = mb_strtolower(trim($input));
        if ($needle === '' || $candidates === []) {
            return null;
        }

        $needleTokens = array_values(array_filter(preg_split('/[\s\/_-]+/u', $needle) ?: []));
        $bestCandidate = null;
        $bestScore = 0.0;

        foreach ($candidates as $candidate) {
            $clean = trim($candidate);
            if ($clean === '') {
                continue;
            }
            $haystack = mb_strtolower($clean);
            if ($haystack === $needle) {
                return $clean;
            }

            $score = 0.0;

            // Substring match
            if (str_contains($haystack, $needle) || str_contains($needle, $haystack)) {
                $score = max($score, 0.78);
            }

            // Shared word token overlap (e.g. "IT Support" <-> "IT Technician" or "Senior Engineer" <-> "Engineer")
            $hayTokens = array_values(array_filter(preg_split('/[\s\/_-]+/u', $haystack) ?: []));
            if ($needleTokens !== [] && $hayTokens !== []) {
                $shared = count(array_intersect($needleTokens, $hayTokens));
                if ($shared > 0) {
                    $tokenScore = ($shared * 2) / (count($needleTokens) + count($hayTokens));
                    $score = max($score, 0.45 + ($tokenScore * 0.45));
                }
            }

            // Edit distance similarity for short typos (e.g. "Enginering" -> "Engineering")
            if (strlen($needle) <= 255 && strlen($haystack) <= 255) {
                $maxLen = max(strlen($needle), strlen($haystack));
                if ($maxLen > 0) {
                    $levScore = 1 - (levenshtein($needle, $haystack) / $maxLen);
                    $score = max($score, $levScore);
                }
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $bestCandidate = $clean;
            }
        }

        return $bestScore >= 0.55 ? $bestCandidate : null;
    }

    /**
     * Cross-validate that Item Name, Item Type (Category), and Brand do not contradict each other.
     *
     * Catches:
     * 1. Brand mismatch: Item Name mentions a different brand than the Brand column (e.g. "Belkin Surge Protector" with Brand "Dell").
     * 2. Item Type mismatch: Fixed-asset computer/phone types paired with consumables/accessories (e.g. "Cat6 Patch Cable" or "A4 Copy Paper" with Item Type "Laptop"),
     *    cross-device contradictions ("Dell Latitude 5440" with "Mobile Phone"), or specific consumable type mismatches ("HDMI Cable" with "USB mouse").
     *
     * @param  list<string>  $activeCategoryNames
     * @param  list<string>  $activeBrandNames
     * @param  list<string>  $errors
     * @param  list<string>  $errorFields
     */
    public static function validateItemConsistency(
        string $itemName,
        ?string $categoryName,
        ?string $brandName,
        array $activeCategoryNames,
        array $activeBrandNames,
        array &$errors,
        array &$errorFields,
        string $categoryFieldLabel = 'Item Type',
    ): void {
        $nameClean = trim($itemName);
        if ($nameClean === '') {
            return;
        }
        $nameLower = mb_strtolower($nameClean);

        // 1. Brand vs. Item Name consistency check
        $brandClean = trim((string) $brandName);
        if ($brandClean !== '') {
            $brandLower = mb_strtolower($brandClean);
            if (! self::containsWholePhrase($nameLower, $brandLower)) {
                $knownBrands = array_values(array_unique(array_merge(
                    $activeBrandNames,
                    [
                        'Belkin', 'Logitech', 'SanDisk', 'Anker', 'UGREEN', 'Canon', 'Brother', 'Epson',
                        'Deli', 'APC', 'Dell', 'HP', 'Acer', 'ASUS', 'Lenovo', 'Apple', 'Samsung',
                        'TP-Link', 'Cisco', 'MikroTik', 'Seagate', 'Kingston', 'Sony', 'Xiaomi',
                        'Redmi', 'Oppo', 'Vivo', 'Huawei', 'Double A',
                    ],
                )));
                // Prefer longest brand phrase first (e.g. "TP-Link" before shorter tokens).
                usort($knownBrands, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

                foreach ($knownBrands as $candidateBrand) {
                    $candTrim = trim($candidateBrand);
                    if ($candTrim === '' || mb_strlen($candTrim) < 2) {
                        continue;
                    }
                    $candLower = mb_strtolower($candTrim);
                    if ($candLower === $brandLower) {
                        continue;
                    }
                    if (self::containsWholePhrase($nameLower, $candLower)) {
                        $errors[] = "Brand '{$brandClean}' does not match '{$candTrim}' in Item Name '{$nameClean}'.";
                        $errorFields[] = 'brand';
                        break;
                    }
                }
            }
        }

        // 2. Item Type vs. Item Name consistency check
        $catClean = trim((string) $categoryName);
        if ($catClean === '') {
            return;
        }
        $catLower = mb_strtolower($catClean);

        // 2a. Fixed-asset computing / device types must not be paired with consumables, accessories, or stationery.
        $fixedDeviceTypes = ['laptop', 'desktop', 'mobile phone', 'smartphone', 'tablet', 'monitor', 'projector', 'server'];
        $consumableSignals = [
            'mouse' => ['usb mouse', 'mouse', 'office equipment'],
            'keyboard' => ['keyboard', 'office equipment'],
            'hdmi' => ['hdmi cable', 'cable', 'office equipment'],
            'cable' => ['hdmi cable', 'cable', 'office equipment'],
            'patch cord' => ['hdmi cable', 'cable', 'office equipment'],
            'toner' => ['printer ink cartridge', 'toner', 'office equipment'],
            'cartridge' => ['printer ink cartridge', 'office equipment'],
            'ink' => ['printer ink cartridge', 'office equipment'],
            'batter' => ['aa batteries', 'batteries', 'office equipment'],
            'paper' => ['office equipment', 'stationery'],
            'ream' => ['office equipment', 'stationery'],
            'marker' => ['office equipment', 'stationery'],
            'cleaning' => ['office equipment'],
            'surge protector' => ['office equipment'],
            'power strip' => ['office equipment'],
            'usb hub' => ['office equipment'],
            'usb-c hub' => ['office equipment'],
            'flash drive' => ['office equipment'],
            'usb 3' => ['office equipment'],
            'charger' => ['office equipment'],
            'adapter' => ['office equipment'],
            'headset' => ['office equipment'],
            'earphone' => ['office equipment'],
            'stapler' => ['office equipment', 'stationery'],
            'notebook' => ['office equipment', 'stationery'],
            'folder' => ['office equipment', 'stationery'],
            'receipt roll' => ['office equipment', 'stationery'],
            'thermal roll' => ['office equipment', 'stationery'],
        ];

        if (in_array($catLower, $fixedDeviceTypes, true)) {
            foreach ($consumableSignals as $keyword => $preferredCategories) {
                if (str_contains($nameLower, $keyword) && ! str_contains($nameLower, $catLower)) {
                    $suggested = self::pickActiveCategory($preferredCategories, $activeCategoryNames, $catLower);
                    $hint = $suggested !== null ? " (Suggested: {$suggested})" : '';
                    $errors[] = "{$categoryFieldLabel} '{$catClean}' does not match '{$nameClean}'{$hint}.";
                    $errorFields[] = 'category';

                    return;
                }
            }
        }

        // 2b. Cross-device contradictions (e.g. Laptop vs Mobile Phone vs Printer vs Tablet)
        $deviceConflicts = [
            'laptop' => ['iphone', 'mobile phone', 'smartphone', 'galaxy', 'redmi', 'ipad', 'tablet', 'printer', 'scanner'],
            'mobile phone' => ['laptop', 'macbook', 'thinkpad', 'latitude', 'probook', 'travelmate', 'desktop', 'printer', 'monitor'],
            'smartphone' => ['laptop', 'macbook', 'thinkpad', 'latitude', 'probook', 'travelmate', 'desktop', 'printer', 'monitor'],
            'desktop' => ['laptop', 'macbook', 'iphone', 'mobile phone', 'smartphone', 'ipad', 'tablet', 'printer'],
            'tablet' => ['laptop', 'macbook', 'thinkpad', 'latitude', 'probook', 'desktop', 'printer', 'monitor'],
            'printer' => ['toner', 'cartridge', 'ink', 'paper', 'laptop', 'macbook', 'iphone', 'mouse', 'keyboard', 'hdmi cable'],
        ];

        if (isset($deviceConflicts[$catLower])) {
            foreach ($deviceConflicts[$catLower] as $conflictWord) {
                if (self::containsWholePhrase($nameLower, $conflictWord) && ! self::containsWholePhrase($nameLower, $catLower)) {
                    $suggested = self::suggestCategoryForKeyword($conflictWord, $activeCategoryNames, $catLower);
                    $hint = $suggested !== null ? " (Suggested: {$suggested})" : '';
                    $errors[] = "{$categoryFieldLabel} '{$catClean}' does not match '{$nameClean}'{$hint}.";
                    $errorFields[] = 'category';

                    return;
                }
            }
        }

        // 2c. Specific consumable type mismatch (e.g. Item Type "USB mouse" used for an "HDMI cable" or "Keyboard")
        $specificConsumableHints = [
            'usb mouse' => ['mouse'],
            'keyboard' => ['keyboard'],
            'hdmi cable' => ['hdmi', 'cable'],
            'printer ink cartridge' => ['ink', 'cartridge', 'toner'],
            'aa batteries' => ['batter'],
        ];

        if (isset($specificConsumableHints[$catLower])) {
            $matchesOwn = false;
            foreach ($specificConsumableHints[$catLower] as $ownWord) {
                if (str_contains($nameLower, $ownWord)) {
                    $matchesOwn = true;
                    break;
                }
            }

            if (! $matchesOwn) {
                $suggested = null;
                foreach ($specificConsumableHints as $otherCat => $otherWords) {
                    if ($otherCat === $catLower) {
                        continue;
                    }
                    foreach ($otherWords as $w) {
                        if (str_contains($nameLower, $w)) {
                            $suggested = self::pickActiveCategory([$otherCat, 'office equipment'], $activeCategoryNames, $catLower);
                            break 2;
                        }
                    }
                }
                if ($suggested === null) {
                    $suggested = self::pickActiveCategory(['office equipment'], $activeCategoryNames, $catLower);
                }
                $hint = $suggested !== null ? " (Suggested: {$suggested})" : '';
                $errors[] = "{$categoryFieldLabel} '{$catClean}' does not match '{$nameClean}'{$hint}.";
                $errorFields[] = 'category';
            }
        }
    }

    private static function containsWholePhrase(string $haystackLower, string $phraseLower): bool
    {
        if ($phraseLower === '') {
            return false;
        }

        return preg_match('/(?<![a-z0-9])'.preg_quote($phraseLower, '/').'(?![a-z0-9])/u', $haystackLower) === 1;
    }

    /**
     * @param  list<string>  $preferredLower
     * @param  list<string>  $activeCategoryNames
     */
    private static function pickActiveCategory(array $preferredLower, array $activeCategoryNames, string $excludeLower): ?string
    {
        $byLower = [];
        foreach ($activeCategoryNames as $name) {
            $byLower[mb_strtolower(trim($name))] = trim($name);
        }

        foreach ($preferredLower as $pref) {
            if ($pref !== $excludeLower && isset($byLower[$pref])) {
                return $byLower[$pref];
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $activeCategoryNames
     */
    private static function suggestCategoryForKeyword(string $keyword, array $activeCategoryNames, string $excludeLower): ?string
    {
        $map = [
            'iphone' => ['mobile phone'],
            'mobile phone' => ['mobile phone'],
            'smartphone' => ['mobile phone'],
            'galaxy' => ['mobile phone'],
            'redmi' => ['mobile phone'],
            'ipad' => ['tablet'],
            'tablet' => ['tablet'],
            'laptop' => ['laptop'],
            'macbook' => ['laptop'],
            'thinkpad' => ['laptop'],
            'latitude' => ['laptop'],
            'probook' => ['laptop'],
            'travelmate' => ['laptop'],
            'desktop' => ['desktop'],
            'printer' => ['printer'],
            'toner' => ['printer ink cartridge', 'office equipment'],
            'cartridge' => ['printer ink cartridge', 'office equipment'],
            'ink' => ['printer ink cartridge', 'office equipment'],
            'paper' => ['office equipment'],
            'mouse' => ['usb mouse', 'office equipment'],
            'keyboard' => ['keyboard', 'office equipment'],
            'hdmi cable' => ['hdmi cable', 'office equipment'],
        ];

        return self::pickActiveCategory($map[$keyword] ?? ['office equipment'], $activeCategoryNames, $excludeLower);
    }

    /**
     * Try to suggest a valid YYYY-MM-DD from common slash/dash human date formats (e.g. 25/11/2026 -> 2026-11-25).
     */
    private static function suggestIsoDate(string $value): ?string
    {
        if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $value, $m)) {
            $a = (int) $m[1];
            $b = (int) $m[2];
            $y = (int) $m[3];
            if (checkdate($b, $a, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $b, $a);
            }
            if (checkdate($a, $b, $y)) {
                return sprintf('%04d-%02d-%02d', $y, $a, $b);
            }
        }

        return null;
    }
}
