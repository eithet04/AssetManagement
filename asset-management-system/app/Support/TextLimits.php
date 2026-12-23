<?php

namespace App\Support;

/**
 * Shared character limits for free-text fields across forms, controllers, and imports.
 */
final class TextLimits
{
    public const NOTE_MAX = 300;

    /** @var list<string> */
    public const NOTE_FIELD_NAMES = [
        'remarks',
        'notes',
        'description',
        'handover_remarks',
        'reviewer_remarks',
        'additional_remarks',
        'technical_notes',
        'repair_description',
        'issue_description',
    ];

    /**
     * Determine whether an input name (plain or bracketed, e.g. items[0][description])
     * represents a Remarks / Notes / Description field.
     */
    public static function isNoteField(string $name): bool
    {
        $normalized = strtolower(trim($name));
        if (in_array($normalized, self::NOTE_FIELD_NAMES, true)) {
            return true;
        }

        if (preg_match('/\[([^\]]+)\]$/', $normalized, $matches) === 1) {
            return in_array($matches[1], self::NOTE_FIELD_NAMES, true);
        }

        return false;
    }
}
