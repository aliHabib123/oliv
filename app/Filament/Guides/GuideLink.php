<?php

namespace App\Filament\Guides;

use App\Filament\Pages\SetupGuides;
use Closure;
use Filament\Actions\Action;
use Filament\Schemas\Components\View;

/**
 * "How to set this up" links next to a form (card 5.5). Guides open in a new tab so nothing typed
 * into the form is lost. A link is only shown to people who may read its guide.
 */
final class GuideLink
{
    /** A header action linking to a guide, for pages. */
    public static function action(Guide $guide, string $label = 'How to set this up'): Action
    {
        return Action::make('guide-'.$guide->value)
            ->label($label)
            ->icon('heroicon-o-question-mark-circle')
            ->color('gray')
            ->url($guide->url())
            ->openUrlInNewTab()
            ->visible(fn (): bool => $guide->canRead());
    }

    /** A header action linking to the guides the user may read; $group jumps to one heading (e.g. "payments"). */
    public static function allGuidesAction(?string $group = null): Action
    {
        return Action::make('setup-guides')
            ->label('Setup guides')
            ->icon('heroicon-o-question-mark-circle')
            ->color('gray')
            ->url(SetupGuides::getUrl().($group !== null ? '#'.$group : ''))
            ->openUrlInNewTab()
            ->visible(fn (): bool => SetupGuides::canAccess());
    }

    /**
     * A link line inside a form section. $guide may be a closure (e.g. the guide for the chosen
     * payment provider); no guide, or one the user may not read, shows nothing.
     *
     * @param  Guide|Closure(): ?Guide  $guide  closures get Filament's usual injections ($get, $record)
     */
    public static function inForm(Guide|Closure $guide, string $key, ?string $section = null, ?string $label = null): View
    {
        return View::make('filament.partials.guide-link')
            ->key($key)
            ->viewData(function ($component) use ($guide, $section, $label): array {
                $guide = $component->evaluate($guide);

                return [
                    'link' => $guide instanceof Guide && $guide->canRead() ? self::data($guide, $section, $label) : null,
                ];
            })
            ->columnSpanFull();
    }

    /**
     * @return array{url: string, label: string, title: string}
     */
    public static function data(Guide $guide, ?string $section = null, ?string $label = null): array
    {
        return [
            'url' => $guide->url($section),
            'label' => $label ?? 'How to set this up',
            'title' => $guide->title(),
        ];
    }

    /**
     * The guide next to a step of the Setup list (card 8.2; SetupChecklist keys), if the user may read it.
     *
     * @return array{url: string, label: string}|null
     */
    public static function forChecklistLine(string $line): ?array
    {
        return match ($line) {
            'shopify' => Guide::Shopify->canRead() ? ['url' => Guide::Shopify->url(), 'label' => 'Guide'] : null,
            'payments' => self::anyPaymentGuide() ? ['url' => SetupGuides::getUrl().'#payments', 'label' => 'Guides'] : null,
            'home_screen' => Guide::HomeScreen->canRead() ? ['url' => Guide::HomeScreen->url(), 'label' => 'Guide'] : null,
            default => null,
        };
    }

    private static function anyPaymentGuide(): bool
    {
        foreach (Guide::cases() as $guide) {
            if ($guide->gateway() !== null && $guide->canRead()) {
                return true;
            }
        }

        return false;
    }
}
