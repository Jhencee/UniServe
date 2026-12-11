<?php
namespace App\Support;

/** Canonical Citizen's Charter duration components with legacy single-unit adapters. */
final class ArtaDuration
{
    public const MAX = 9007199254740991;
    public const COMPONENTS = ['workingDays', 'hours', 'minutes'];

    public static function normalize(mixed $components, mixed $legacyTime = null, mixed $legacyUnit = null): ?array
    {
        if (is_array($components)) {
            $normalized = [];
            foreach (self::COMPONENTS as $key) {
                $value = $components[$key] ?? 0;
                if (is_string($value) && ctype_digit($value)) $value = (int)$value;
                if (!is_int($value) || $value < 0 || $value > self::MAX) return null;
                $normalized[$key] = $value;
            }
            return $normalized;
        }

        if (is_string($legacyTime) && ctype_digit($legacyTime)) $legacyTime = (int)$legacyTime;
        if (!is_int($legacyTime) || $legacyTime < 1 || $legacyTime > self::MAX) return null;
        $key = match ($legacyUnit) {
            'Working Days' => 'workingDays',
            'Hours' => 'hours',
            'Minutes' => 'minutes',
            default => null,
        };
        if ($key === null) return null;
        return ['workingDays' => 0, 'hours' => 0, 'minutes' => 0, $key => $legacyTime];
    }

    public static function isPositive(array $components): bool
    {
        return array_sum($components) > 0;
    }

    public static function isSingleUnit(array $components): bool
    {
        return count(array_filter($components, static fn($value) => $value > 0)) === 1;
    }

    public static function legacyPair(array $components): array
    {
        foreach (['workingDays' => 'Working Days', 'hours' => 'Hours', 'minutes' => 'Minutes'] as $key => $unit) {
            if (($components[$key] ?? 0) > 0 && self::isSingleUnit($components)) return [$components[$key], $unit];
        }
        return [null, null];
    }

    public static function format(array $components): string
    {
        $parts = [];
        foreach (['workingDays' => 'working day', 'hours' => 'hour', 'minutes' => 'minute'] as $key => $label) {
            $value = (int)($components[$key] ?? 0);
            if ($value > 0) $parts[] = $value.' '.$label.($value === 1 ? '' : 's');
        }
        return implode(', ', $parts);
    }
}
