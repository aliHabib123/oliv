<?php

namespace App\Support;

/**
 * HTTP timeout for store API calls. Normally the caller's default; reads made for the home
 * screen and the portal editor run with a shorter one (StoreTimeout::during()), so a slow
 * store can't hold up /v1/home or the editor for long.
 */
final class StoreTimeout
{
    private static ?int $override = null;

    public static function seconds(int $default): int
    {
        return self::$override !== null ? min(self::$override, $default) : $default;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function during(int $seconds, callable $callback): mixed
    {
        $previous = self::$override;
        self::$override = $seconds;

        try {
            return $callback();
        } finally {
            self::$override = $previous;
        }
    }
}
