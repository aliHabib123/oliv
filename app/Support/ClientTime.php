<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Times the portal shows to a client: stored in UTC (ISO 8601 with a trailing Z, as the
 * contracts require), shown and typed in the client's time zone (Tenant::timezoneName()).
 */
final class ClientTime
{
    /** Contract format: "2026-12-01T18:00:00Z". */
    public const UTC_FORMAT = 'Y-m-d\TH:i:s\Z';

    /** How the portal shows a schedule time: "1 Dec 2026, 22:00". */
    public const DISPLAY_FORMAT = 'j M Y, H:i';

    /**
     * A time to the contract's UTC string. Values with a zone (trailing Z or an offset) keep it;
     * plain values ("2026-12-01 22:00:00", as the editor holds them) are read in $timezone.
     * Null when empty or unreadable.
     */
    public static function toUtc(mixed $value, string $timezone): ?string
    {
        if ($value instanceof CarbonInterface) {
            return $value->copy()->utc()->format(self::UTC_FORMAT);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        try {
            $at = self::hasZone($value) ? Carbon::parse($value) : Carbon::parse($value, $timezone);
        } catch (\Throwable) {
            return null;
        }

        return $at->utc()->format(self::UTC_FORMAT);
    }

    /**
     * A stored UTC time in the client's zone, e.g. "1 Dec 2026, 22:00". Null when empty or unreadable.
     */
    public static function format(mixed $utc, string $timezone, string $format = self::DISPLAY_FORMAT): ?string
    {
        $at = self::parse($utc);

        return $at?->timezone($timezone)->format($format);
    }

    public static function parse(mixed $utc): ?Carbon
    {
        if ($utc instanceof CarbonInterface) {
            return Carbon::instance($utc)->utc();
        }

        if (! is_string($utc) || trim($utc) === '') {
            return null;
        }

        try {
            return Carbon::parse($utc, 'UTC')->utc();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Short name of a zone for labels: "Dubai (GMT+4)", "London (GMT+0)" in winter, "(GMT+1)" in summer.
     */
    public static function label(string $timezone, ?CarbonInterface $at = null): string
    {
        $city = str_replace('_', ' ', str_contains($timezone, '/') ? substr($timezone, (int) strrpos($timezone, '/') + 1) : $timezone);

        return $city.' (GMT'.self::offset($timezone, $at).')';
    }

    /** "+4", "-3", "+5:30", "+0": the zone's offset from GMT at $at (default now). */
    public static function offset(string $timezone, ?CarbonInterface $at = null): string
    {
        $offset = Carbon::instance($at ?? Carbon::now())->timezone($timezone)->format('P');

        return $offset === '+00:00' ? '+0' : (string) preg_replace(['/:00$/', '/^([+-])0/'], ['', '$1'], $offset);
    }

    private static function hasZone(string $value): bool
    {
        return (bool) preg_match('/(Z|[+-]\d{2}:?\d{2})$/i', $value);
    }
}
