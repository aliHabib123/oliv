<?php

namespace App\Filament\Schemas;

use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Home\StarterHome;
use App\Services\Home\StarterHomeException;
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
 * - forClient(): the client's Branding page (card 3.22), a collapsed "Industry and template" section
 *   showing the current industry (and the template chosen at sign-up) and a "Change industry"
 *   action. One vocabulary with the sign-up Template step (card 6.13): industries are
 *   Theme::industryLabel() ("Fashion and lifestyle"), templates are the preset names. Staff keep
 *   the technical theme name ("Fashion") on the Client form.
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
     * Client's "Industry and template" section for the Branding page: collapsed by default.
     *
     * @param  Closure(): ?Tenant  $tenant  Must resolve the client from the session, never from component state.
     */
    public static function forClient(Closure $tenant): Section
    {
        $current = function (Component|Action $component) use ($tenant): ?Theme {
            $client = $component->evaluate($tenant);

            return $client instanceof Tenant ? ($client->theme ?? Theme::default()) : null;
        };

        return Section::make('Industry and template')
            ->key('app-template')
            ->description('Your industry sets your app\'s fonts, layout and the sections your Home screen can use. Your brand colors stay the same.')
            ->icon('heroicon-o-swatch')
            ->collapsible()
            ->collapsed()
            // The current template, readable without expanding the section.
            ->afterHeader([
                Text::make(fn (Text $component): string => $current($component)?->industryLabel() ?? '')
                    ->badge()
                    ->color('gray')
                    ->visible(fn (Text $component): bool => $current($component) !== null),
            ])
            ->schema([
                View::make('filament.components.app-template')
                    ->viewData(fn (View $component): array => [
                        'theme' => $current($component),
                        'template' => self::chosenTemplate($component->evaluate($tenant), $current($component)),
                        'brand' => self::brand($component->evaluate($tenant)),
                    ]),
            ])
            ->footer([
                Action::make('changeTemplate')
                    ->label('Change industry')
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('gray')
                    ->visible(fn (Action $action): bool => self::mayChange(auth()->user(), $action->evaluate($tenant)))
                    ->modalHeading('Change industry')
                    ->modalDescription('Pick the industry your app is set up for. Fonts, layout and some accent colors change; your brand colors stay. You\'ll see what changes before anything is switched.')
                    ->modalIcon('heroicon-o-swatch')
                    ->modalWidth(Width::FiveExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->schema([self::cards($tenant, forClient: true)]),
            ]);
    }

    private static function cards(Closure $tenant, bool $forClient): Grid
    {
        $themes = Theme::query()->orderBy('id')->get();

        // Card 8.2: every industry's templates in one query, and the client's chosen template read
        // once per render (not per card or per button).
        $templates = $forClient
            ? Preset::query()->availableForThemes($themes->modelKeys())->orderBy('id')->get()->groupBy('theme_id')
            : collect();
        $chosenId = self::onceFor(fn (Action $action): ?int => ($client = $action->evaluate($tenant)) instanceof Tenant
            ? app(StarterHome::class)->chosenPresetId($client)
            : null);

        return Grid::make(['default' => 1, 'lg' => 2])
            ->schema($themes
                ->map(fn (Theme $theme): Component => self::card($theme, $tenant, $forClient, $templates->get($theme->id, collect())->all(), $chosenId))
                ->all());
    }

    /**
     * The first answer of $resolve, kept for every later call (one render).
     *
     * @template T
     *
     * @param  Closure(Action): T  $resolve
     * @return Closure(Action): T
     */
    private static function onceFor(Closure $resolve): Closure
    {
        $resolved = false;
        $value = null;

        return function (Action $action) use ($resolve, &$resolved, &$value) {
            if (! $resolved) {
                $value = $resolve($action);
                $resolved = true;
            }

            return $value;
        };
    }

    /**
     * @param  list<Preset>  $templates  the industry's templates (clients only)
     * @param  Closure(Action): ?int  $chosenId  the client's chosen template
     */
    private static function card(Theme $theme, Closure $tenant, bool $forClient, array $templates = [], ?Closure $chosenId = null): Section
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

        return Section::make($forClient ? $theme->industryLabel() : $theme->name)
            ->key($forClient ? 'template-'.$theme->id : 'theme-'.$theme->key)
            ->compact()
            ->extraAttributes(fn (Section $component): array => [
                'class' => $isCurrent($component) ? 'yc-theme-card yc-theme-card-current' : 'yc-theme-card',
            ])
            ->afterHeader([
                Text::make($forClient ? 'Current industry' : 'Current theme')
                    ->badge()
                    ->color('success')
                    ->visible(fn (Text $component): bool => $isCurrent($component)),

                self::switchAction($theme, $tenant, $forClient)
                    ->visible(fn (Action $action): bool => ! $isCurrent($action)),

                // Card 8.2: clients pick one of the industry's templates here too, saved the same
                // way as the sign-up Template step (StarterHome::apply), so Setup's template step
                // has one rule wherever the template was picked.
                ...($forClient ? self::templateActions($theme, $tenant, $templates, $chosenId) : []),
            ])
            ->schema($preview);
    }

    private static function switchAction(Theme $theme, Closure $tenant, bool $forClient): Action
    {
        $label = $forClient ? $theme->industryLabel() : $theme->name;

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
                // keeps the loaded relation in step, so the page re-renders with the new industry.
                $client->theme()->associate($theme)->save();

                Notification::make()
                    ->title(($forClient ? 'Industry changed to ' : 'Theme switched to ').$label)
                    ->success()
                    ->send();

                // Back to the page, which now shows the new industry.
                $action->cancelParentActions();
            });
    }

    /**
     * "Use <template>" for each of the industry's templates, except the one already chosen.
     *
     * @param  list<Preset>  $templates
     * @param  Closure(Action): ?int  $chosenId
     * @return list<Action>
     */
    private static function templateActions(Theme $theme, Closure $tenant, array $templates, Closure $chosenId): array
    {
        return collect($templates)
            ->map(fn (Preset $preset): Action => Action::make('useStarter'.$preset->id)
                ->label('Use '.$preset->name.' template')
                ->size('sm')
                ->color('gray')
                ->requiresConfirmation()
                ->icon('heroicon-o-squares-2x2')
                ->modalIcon('heroicon-o-squares-2x2')
                ->modalWidth(Width::Large)
                ->modalHeading('Use the '.$preset->name.' template?')
                ->modalDescription('Your Home screen starts from this template unless you have changed it since; your own changes are kept.')
                ->modalContent(function (Action $action) use ($theme, $tenant) {
                    $client = self::authorizedTenant($action->evaluate($tenant), true);

                    return view('filament.components.theme-switch-confirm', [
                        'hidden' => app(ThemeSwitchPreview::class)->hiddenSections($client, $theme),
                    ]);
                })
                ->modalSubmitActionLabel('Use '.$preset->name)
                ->visible(fn (Action $action): bool => $chosenId($action) !== $preset->id)
                ->action(function (Action $action) use ($preset, $tenant): void {
                    $client = self::authorizedTenant($action->evaluate($tenant), true);

                    try {
                        $filled = app(StarterHome::class)->apply($client, $preset);
                    } catch (StarterHomeException) {
                        Notification::make()
                            ->title('This template can\'t be used right now')
                            ->body('Nothing was changed. Try another template, or contact us.')
                            ->danger()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Template changed to '.$preset->name)
                        ->body($filled ? 'Your Home screen now starts from it.' : 'Your edited Home screen was kept as it is.')
                        ->success()
                        ->send();

                    $action->cancelParentActions();
                }))
            ->all();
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

    /** The template (preset) the client chose at sign-up, while it still belongs to their current industry. */
    private static function chosenTemplate(mixed $tenant, ?Theme $theme): ?Preset
    {
        $preset = $tenant instanceof Tenant ? app(StarterHome::class)->chosenPreset($tenant) : null;

        return $preset !== null && $theme !== null && $preset->theme_id === $theme->id ? $preset : null;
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
