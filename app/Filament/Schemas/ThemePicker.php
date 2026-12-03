<?php

namespace App\Filament\Schemas;

use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Home\ThemeBranding;
use App\Services\Home\ThemeSwitchPreview;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Illuminate\Support\Str;

/**
 * Theme picker, in two places:
 *
 * - make(): staff, on the Client edit form (card 3.17). Themes by name ("Fashion", "Grocery").
 * - forClient(): the client's Branding page (card 3.22), a collapsed "App template" section
 *   showing the current template and a "Change template" action. Themes are "Template 1",
 *   "Template 2" (Theme::clientLabel()); industry names never reach the client's screen.
 *
 * Switching goes through a confirm modal listing the sections the new theme would hide.
 * Nothing is deleted: the Tenant hook bumps the home cache and HomeScreenService filters at
 * serve time. Every switch is authorised on the server (authorizedTenant), so it can't be
 * called through Livewire by someone who isn't allowed.
 */
class ThemePicker
{
    /** Client roles that may change their own client's template. Editors can't. */
    public const CLIENT_ROLES = ['owner', 'admin'];

    /**
     * Staff picker for the Client form.
     *
     * @param  Closure(): ?Tenant  $tenant  Evaluated by Filament, so it may ask for $record.
     */
    public static function make(Closure $tenant): Section
    {
        return Section::make('Theme')
            ->description('Sets the client\'s app colors, fonts and the sections their home screen can use. Switching never deletes anything: sections the new theme doesn\'t use are hidden, and come back if you switch back.')
            ->visible(fn (): bool => self::isStaff())
            ->schema([self::cards($tenant, forClient: false)]);
    }

    /**
     * Client's "App template" section for the Branding page: collapsed by default.
     *
     * @param  Closure(): ?Tenant  $tenant  Must resolve the client from the session, never from component state.
     */
    public static function forClient(Closure $tenant): Section
    {
        $current = function (Component|Action $component) use ($tenant): ?Theme {
            $client = $component->evaluate($tenant);

            return $client instanceof Tenant ? ($client->theme ?? Theme::default()) : null;
        };

        return Section::make('App template')
            ->key('app-template')
            ->description('Sets your app\'s fonts, layout and the sections your Home screen can use. Your brand colors stay the same.')
            ->icon('heroicon-o-swatch')
            ->collapsible()
            ->collapsed()
            // The current template, readable without expanding the section.
            ->afterHeader([
                Text::make(fn (Text $component): string => $current($component)?->clientLabel() ?? '')
                    ->badge()
                    ->color('gray')
                    ->visible(fn (Text $component): bool => $current($component) !== null),
            ])
            ->schema([
                View::make('filament.components.app-template')
                    ->viewData(fn (View $component): array => [
                        'theme' => $current($component),
                        'brand' => self::brand($component->evaluate($tenant)),
                    ]),
            ])
            ->footer([
                Action::make('changeTemplate')
                    ->label('Change template')
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('gray')
                    ->visible(fn (Action $action): bool => self::mayChange(auth()->user(), $action->evaluate($tenant)))
                    ->modalHeading('Change template')
                    ->modalDescription('Pick the template your app uses. Fonts, layout and some accent colors change; your brand colors stay. You\'ll see what changes before anything is switched.')
                    ->modalIcon('heroicon-o-swatch')
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->schema([self::cards($tenant, forClient: true)]),
            ]);
    }

    private static function cards(Closure $tenant, bool $forClient): Grid
    {
        return Grid::make(['default' => 1, 'lg' => 2])
            ->schema(Theme::query()->orderBy('id')->get()
                ->map(fn (Theme $theme): Component => self::card($theme, $tenant, $forClient))
                ->all());
    }

    private static function card(Theme $theme, Closure $tenant, bool $forClient): Section
    {
        $isCurrent = function (Component|Action $component) use ($theme, $tenant): bool {
            $client = $component->evaluate($tenant);

            return $client instanceof Tenant && self::currentThemeId($client) === $theme->id;
        };

        // Clients see each template with their own brand colors over it, as their app would look.
        $viewData = fn (View $component): array => [
            'theme' => $theme,
            'brand' => $forClient ? self::brand($component->evaluate($tenant)) : [],
        ];

        $preview = [View::make('filament.components.theme-preview')->viewData($viewData)];

        if ($forClient) {
            $preview[] = View::make('filament.components.theme-sample')->viewData($viewData);
        }

        return Section::make($forClient ? $theme->clientLabel() : $theme->name)
            ->key($forClient ? 'template-'.$theme->id : 'theme-'.$theme->key)
            ->compact()
            ->extraAttributes(fn (Section $component): array => [
                'class' => $isCurrent($component) ? 'yc-theme-card yc-theme-card-current' : 'yc-theme-card',
            ])
            ->afterHeader([
                Text::make($forClient ? 'Current template' : 'Current theme')
                    ->badge()
                    ->color('success')
                    ->visible(fn (Text $component): bool => $isCurrent($component)),

                self::switchAction($theme, $tenant, $forClient)
                    ->visible(fn (Action $action): bool => ! $isCurrent($action)),
            ])
            ->schema($preview);
    }

    private static function switchAction(Theme $theme, Closure $tenant, bool $forClient): Action
    {
        $label = $forClient ? $theme->clientLabel() : $theme->name;

        return Action::make($forClient ? 'useTemplate'.$theme->id : Str::camel('use_theme_'.$theme->key))
            ->label('Use '.$label)
            ->size('sm')
            ->requiresConfirmation()
            ->icon('heroicon-o-swatch')
            ->modalIcon('heroicon-o-swatch')
            ->modalWidth(Width::Large)
            ->modalHeading('Switch to '.$label.'?')
            ->modalDescription(null)
            ->modalContent(function (Action $action) use ($theme, $tenant, $forClient) {
                $client = self::authorizedTenant($action->evaluate($tenant), $forClient);

                return view('filament.components.theme-switch-confirm', [
                    'hidden' => app(ThemeSwitchPreview::class)->hiddenSections($client, $theme),
                ]);
            })
            ->modalSubmitActionLabel('Switch to '.$label)
            ->action(function (Action $action) use ($theme, $tenant, $forClient, $label): void {
                $client = self::authorizedTenant($action->evaluate($tenant), $forClient);

                // The Tenant updated hook clears the client's home cache after commit. associate()
                // keeps the loaded relation in step, so the page re-renders with the new template.
                $client->theme()->associate($theme)->save();

                Notification::make()
                    ->title(($forClient ? 'Template changed to ' : 'Theme switched to ').$label)
                    ->success()
                    ->send();

                // Back to the page, which now shows the new template.
                $action->cancelParentActions();
            });
    }

    /**
     * The client's saved brand colors (Branding), drawn over a template's.
     *
     * @return array{primary_color?: string, secondary_color?: string}
     */
    private static function brand(mixed $tenant): array
    {
        return $tenant instanceof Tenant ? ThemeBranding::brandColors($tenant) : [];
    }

    public static function currentThemeId(Tenant $tenant): ?int
    {
        return $tenant->theme_id ?? Theme::default()?->id;
    }

    public static function isStaff(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    /** Staff may change any client's template; a client's owner or admin only their own. */
    public static function mayChange(?User $user, mixed $tenant): bool
    {
        if (! $user instanceof User || ! $tenant instanceof Tenant) {
            return false;
        }

        if ($user->hasRole('super_admin')) {
            return true;
        }

        return $user->tenant_id !== null
            && (int) $user->tenant_id === (int) $tenant->getKey()
            && $user->hasAnyRole(self::CLIENT_ROLES);
    }

    /**
     * The staff picker (Client form) is staff only; the client's own (Branding) also lets that
     * client's owner or admin switch.
     */
    private static function authorizedTenant(mixed $tenant, bool $forClient): Tenant
    {
        $allowed = $forClient ? self::mayChange(auth()->user(), $tenant) : self::isStaff();

        abort_unless($allowed && $tenant instanceof Tenant, 403);

        return $tenant;
    }
}
