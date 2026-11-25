<?php

namespace App\Filament\Forms\Components;

use App\Services\Welcome\WelcomeScreens;
use Filament\Forms\Components\ToggleButtons;

/**
 * Picks a benefit's icon on the Welcome screens page: one button per built-in icon
 * (WelcomeScreens::ICONS), shown as the icon with its meaning. The state is the icon key the
 * app draws; there is no upload, so every client's icons match their theme.
 */
class BenefitIconPicker extends ToggleButtons
{
    /** What each icon key means, for the client. */
    public const LABELS = [
        'truck' => 'Delivery',
        'return' => 'Returns',
        'secure' => 'Secure payment',
        'wallet' => 'Pay your way',
        'gift' => 'Gifts',
        'star' => 'Quality',
        'support' => 'Support',
        'clock' => 'Fast',
        'tag' => 'Deals',
        'leaf' => 'Fresh',
        'heart' => 'Care',
        'check' => 'Other',
    ];

    /** The portal's drawing of each icon key (the app has its own set with the same meanings). */
    public const ICONS = [
        'truck' => 'heroicon-o-truck',
        'return' => 'heroicon-o-arrow-uturn-left',
        'secure' => 'heroicon-o-lock-closed',
        'wallet' => 'heroicon-o-wallet',
        'gift' => 'heroicon-o-gift',
        'star' => 'heroicon-o-star',
        'support' => 'heroicon-o-chat-bubble-left-right',
        'clock' => 'heroicon-o-clock',
        'tag' => 'heroicon-o-tag',
        'leaf' => 'yc-leaf',
        'heart' => 'heroicon-o-heart',
        'check' => 'heroicon-o-check-circle',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Icon');
        $this->options(array_combine(WelcomeScreens::ICONS, array_map(fn (string $key): string => self::LABELS[$key], WelcomeScreens::ICONS)));
        $this->icons(array_intersect_key(self::ICONS, array_flip(WelcomeScreens::ICONS)));
        $this->inline();
        $this->required();
        $this->default(WelcomeScreens::DEFAULT_ICON);
        $this->in(WelcomeScreens::ICONS);
        $this->extraAttributes(['class' => 'yc-icon-picker']);
    }

    public static function icon(?string $key): string
    {
        return self::ICONS[$key] ?? self::ICONS[WelcomeScreens::DEFAULT_ICON];
    }
}
