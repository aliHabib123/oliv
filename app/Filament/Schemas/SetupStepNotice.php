<?php

namespace App\Filament\Schemas;

use App\Filament\Pages\Setup;
use App\Models\Tenant;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupStepAccess;
use Closure;
use Filament\Schemas\Components\View;
use Illuminate\Support\HtmlString;

/**
 * Card 10.12: the banner at the top of a page behind a Setup step while the step is closed ("Sent
 * to YottoCode", "Locked after your app went live", with "Ask for a change") or reopened by
 * YottoCode (with staff's reason). Never shown to staff, who are never locked (SetupEditing).
 */
final class SetupStepNotice
{
    /**
     * @param  Closure(): ?Tenant  $tenant  resolved from the session, never from component state
     */
    public static function make(string $step, Closure $tenant, ?string $key = null): View
    {
        return View::make('filament.partials.setup-step-notice')
            ->key($key ?? 'setup-step-notice-'.$step)
            ->viewData(fn (View $component): array => self::viewData($component->evaluate($tenant), $step))
            ->visible(fn (View $component): bool => self::shows($component->evaluate($tenant), $step))
            ->columnSpanFull();
    }

    /** The same banner where there is no form to put it in (Payments' list). */
    public static function html(?Tenant $tenant, string $step): ?HtmlString
    {
        return self::shows($tenant, $step)
            ? new HtmlString(view('filament.partials.setup-step-notice', self::viewData($tenant, $step))->render())
            : null;
    }

    public static function shows(?Tenant $tenant, string $step): bool
    {
        if (! $tenant instanceof Tenant || auth()->user()?->hasRole('super_admin')) {
            return false;
        }

        $access = app(SetupEditing::class)->access($tenant, $step);

        return $access->closed() || $access->reopened();
    }

    /** @return array{access: ?SetupStepAccess, setupUrl: ?string} */
    private static function viewData(?Tenant $tenant, string $step): array
    {
        return [
            'access' => $tenant instanceof Tenant ? app(SetupEditing::class)->access($tenant, $step) : null,
            'setupUrl' => Setup::shownToClient() ? Setup::getUrl() : null,
        ];
    }
}
