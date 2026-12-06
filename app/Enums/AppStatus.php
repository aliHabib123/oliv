<?php

namespace App\Enums;

/**
 * Where a client's app is on its way to the stores (card 5.3). Staff set it on the Client form;
 * the client sees it on their Overview and their owner gets an email on every change
 * (App\Services\AppStatusChanger, the one place that changes it).
 *
 * Words shown to the client (portal and email) live in lang/{en,ar}/app_status.php.
 */
enum AppStatus: string
{
    case SettingUp = 'setting_up';
    case ReadyToPublish = 'ready_to_publish';
    case Building = 'building';
    case InReview = 'in_review';
    case NeedsAction = 'needs_action';
    case Live = 'live';

    public const DEFAULT = self::SettingUp;

    /** The usual order an app moves through; "Needs your action" can happen at any point. */
    public const STEPS = [self::SettingUp, self::ReadyToPublish, self::Building, self::InReview, self::Live];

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
            self::ReadyToPublish, self::Building, self::InReview => 'info',
            self::NeedsAction => 'warning',
            self::Live => 'success',
        };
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
