<?php

namespace App\Enums;

/**
 * Card 10.4: the platforms a client's app is built and published for. Each has its own status
 * (App\Models\AppPlatformStatus) and timeline (App\Models\AppStatusEvent).
 */
enum AppPlatform: string
{
    case Ios = 'ios';
    case Android = 'android';

    /** "iOS" / "Android", in the client's language (lang/{en,ar}/app_status.php). */
    public function label(?string $locale = null): string
    {
        return (string) __("app_status.platforms.{$this->value}", [], $locale);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $platform): string => $platform->value, self::cases());
    }

    /** @return array<string, string> value => English label, for staff's pickers */
    public static function options(): array
    {
        return array_combine(self::values(), array_map(fn (self $platform): string => $platform->label('en'), self::cases()));
    }
}
