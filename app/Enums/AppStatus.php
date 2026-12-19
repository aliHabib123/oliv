<?php

namespace App\Enums;

/**
 * Where a client's app is on its way to the stores (card 5.3). The client moves it from Setting up to
 * Submitted ("Submit my app", card 10.3); staff set the rest on the Client form. The client sees it on their Overview and their owner gets an email on every change
 * (App\Services\AppStatusChanger, the one place that changes it).
 *
 * Words shown to the client (portal and email) live in lang/{en,ar}/app_status.php.
 */
enum AppStatus: string
{
    case SettingUp = 'setting_up';
    /** Card 10.3: the client finished Setup and pressed "Submit my app" (App\Services\AppSubmitter). */
    case Submitted = 'submitted';
    case Building = 'building';
    case InReview = 'in_review';
    case NeedsAction = 'needs_action';
    case Live = 'live';

    public const DEFAULT = self::SettingUp;

    /** The usual order an app moves through; "Needs your action" can happen at any point. */
    public const STEPS = [self::SettingUp, self::Submitted, self::Building, self::InReview, self::Live];

    public function label(?string $locale = null): string
    {
        return (string) __("app_status.{$this->value}.label", [], $locale);
    }

    /** What the status means for the client, in plain words. */
    public function description(?string $locale = null): string
    {
        return (string) __("app_status.{$this->value}.description", [], $locale);
    }

    /** Filament colour for the badge. */
    public function color(): string
    {
        return match ($this) {
            self::SettingUp => 'gray',
            self::Submitted, self::Building, self::InReview => 'info',
            self::NeedsAction => 'warning',
            self::Live => 'success',
        };
    }

    /**
     * Card 10.3: the app has been submitted (or is further along), so changes to what goes into the
     * build (app name, icon, splash, Firebase, sign-in) only reach shoppers with the next app version.
     */
    public function hasBuild(): bool
    {
        return $this !== self::SettingUp;
    }

    public function needsReason(): bool
    {
        return $this === self::NeedsAction;
    }

    /**
     * @return array<string, string> value => English label, for staff's picker
     */
    public static function options(): array
    {
        return array_column(array_map(fn (self $status) => ['value' => $status->value, 'label' => $status->label('en')], self::cases()), 'label', 'value');
    }
}
