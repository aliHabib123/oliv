<?php

namespace App\Filament\Schemas;

use App\Models\Preset;
use App\Models\Tenant;
use App\Models\Theme;
use App\Models\User;
use App\Services\Home\StarterHome;
use App\Services\Home\StarterHomeException;
use App\Services\Home\TemplateCatalog;
use App\Services\Home\ThemeBranding;
use App\Services\Home\ThemeSwitchPreview;
use App\Services\Onboarding\WizardPreview;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupStepClosed;
use Closure;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Theme picker, in two places:
 *
 * - make(): staff, on the Client edit form (card 3.17). Themes by name ("Fashion", "Grocery"),
 *   switching the theme alone.
 * - forClient(): the client's Branding page (card 3.22), a collapsed "Industry and template" section
 *   showing the current industry (and the template in use) and a "Change industry or template"
 *   action. Card 8.4: that action opens the same industry and template picker as the sign-up
 *   Template step (<x-template-picker>, TemplateCatalog), and "Use this template" saves the choice
 *   through StarterHome::apply exactly as sign-up does, so Setup's template step has one rule.
 *   Industries are Theme::industryLabel() ("Fashion and lifestyle"), templates the preset names.
 *
 * Every change goes through a confirm modal: what happens to the Home screen and, when the industry
 * changes, the sections the new one would hide. Nothing is deleted: the Tenant hook bumps the home
 * cache and HomeScreenService filters at serve time. Every change is authorised on the server
 * (authorizedTenant), so it can't be called through Livewire by someone who isn't allowed.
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
            ->schema([self::cards($tenant)]);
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
                // Card 10.12: closed after submitting, or reopened by YottoCode.
                SetupStepNotice::make('template', $tenant),
                View::make('filament.components.app-template')
                    ->viewData(fn (View $component): array => [
                        'theme' => $current($component),
                        'template' => self::chosenTemplate($component->evaluate($tenant), $current($component)),
                        'brand' => self::brand($component->evaluate($tenant)),
                    ]),
            ])
            ->footer([
                Action::make('changeTemplate')
                    ->label('Change industry or template')
                    ->icon('heroicon-o-arrows-right-left')
                    ->color('gray')
                    ->visible(fn (Action $action): bool => self::mayChange(auth()->user(), $action->evaluate($tenant)) && self::templateOpen($action->evaluate($tenant)))
                    ->modalHeading('Choose your industry and template')
                    ->modalDescription('Pick the kind of store you run, then a template for your Home screen. Fonts, layout and some accent colors come with the industry; your brand colors stay. You\'ll see what changes before anything is switched.')
                    ->modalIcon('heroicon-o-swatch')
                    ->modalWidth(Width::SevenExtraLarge)
                    ->stickyModalFooter()
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(fn (Action $action) => self::picker(self::authorizedTenant($action->evaluate($tenant), true)))
                    ->extraModalFooterActions([self::useTemplateAction($tenant)]),
            ]);
    }

    /** The shared picker (card 8.4), opened on the template the client uses now. */
    private static function picker(Tenant $client): ViewContract
    {
        $catalog = app(TemplateCatalog::class);
        $industries = $catalog->industries();
        $current = self::templateInUse($client, $catalog->templates($industries));
        $selected = $catalog->selected($client, $industries, [$current]);

        return view('filament.components.template-picker', [
            'industries' => app(WizardPreview::class)->industries($client, $industries),
            'selectedTemplate' => $selected?->id,
            'selectedIndustry' => $selected?->theme_id,
            'currentTemplate' => $current,
        ]);
    }

    /**
     * The id of the template the client chose, while it is offered and belongs to their current industry.
     *
     * @param  Collection<int, Preset>  $offered
     */
    private static function templateInUse(Tenant $client, Collection $offered): ?int
    {
        $preset = $offered->get((int) app(StarterHome::class)->chosenPresetId($client));

        return $preset !== null && $preset->theme_id === self::currentThemeId($client) ? $preset->id : null;
    }

    /**
     * "Use this template" in the picker's footer: sends the ticked template (the picker's radios are
     * plain inputs, read on click) and asks to confirm, showing what happens to the Home screen and the
     * sections a new industry would hide. Saved through StarterHome::apply, as at sign-up.
     */
    private static function useTemplateAction(Closure $tenant): Action
    {
        // One lookup per template per request, however often the modal asks.
        $found = [];
        $offered = function (array $arguments) use (&$found): ?Preset {
            $id = $arguments['preset'] ?? null;

            if (! is_numeric($id)) {
                return null;
            }

            if (! array_key_exists((int) $id, $found)) {
                $found[(int) $id] = app(TemplateCatalog::class)->find($id);
            }

            return $found[(int) $id];
        };

        return Action::make('useTemplate')
            ->label('Use this template')
            ->icon('heroicon-o-check')
            ->color('primary')
            ->alpineClickHandler("\$wire.mountAction('useTemplate', { preset: Number(document.querySelector('[data-template-picker] [data-template-choice]:checked')?.value) || null })")
            ->requiresConfirmation()
            ->modalIcon('heroicon-o-squares-2x2')
            ->modalWidth(Width::Large)
            ->modalHeading(fn (array $arguments): string => ($preset = $offered($arguments)) ? 'Use the '.$preset->name.' template?' : 'Pick a template')
            ->modalDescription('Nothing changes until you confirm.')
            ->modalContent(function (Action $action, array $arguments) use ($tenant, $offered) {
                $client = self::authorizedTenant($action->evaluate($tenant), true);
                $preset = $offered($arguments);

                if ($preset === null) {
                    return view('filament.components.template-change-confirm', ['preset' => null]);
                }

                $fills = app(StarterHome::class)->wouldFill($client);
                $changesIndustry = self::currentThemeId($client) !== $preset->theme_id;

                return view('filament.components.template-change-confirm', [
                    'preset' => $preset,
                    'fills' => $fills,
                    'changesIndustry' => $changesIndustry,
                    'hidden' => $changesIndustry ? app(ThemeSwitchPreview::class)->hiddenSections($client, $preset->theme, exceptDefaultTab: $fills) : [],
                ]);
            })
            ->modalSubmitAction(fn (Action $action, array $arguments): Action|false => $offered($arguments) ? $action : false)
            ->modalSubmitActionLabel(fn (array $arguments): string => 'Use '.($offered($arguments)?->name ?? 'template'))
            ->action(function (Action $action, array $arguments) use ($tenant, $offered): void {
                $client = self::authorizedTenant($action->evaluate($tenant), true);
                $preset = $offered($arguments);

                if ($preset === null) {
                    Notification::make()->title('Pick one of the templates shown')->danger()->send();

                    return;
                }

                // Card 10.12: the template went into the build the client sent to YottoCode.
                try {
                    app(SetupEditing::class)->guard(auth()->user(), $client, 'template');
                } catch (SetupStepClosed $e) {
                    Notification::make()->title(SetupStepClosed::TITLE)->body($e->getMessage())->danger()->send();
                    $action->cancelParentActions();

                    return;
                }

                $changesIndustry = self::currentThemeId($client) !== $preset->theme_id;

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

                // The page re-renders with the new industry.
                $client->unsetRelation('theme');
                app(SetupEditing::class)->recordChange(auth()->user(), $client, 'template');

                Notification::make()
                    ->title('Template changed to '.$preset->name)
                    ->body(trim(($changesIndustry ? 'Your industry is now '.$preset->theme->industryLabel().'. ' : '')
                        .($filled ? 'Your Home screen now starts from it.' : 'Your edited Home screen was kept as it is.')))
                    ->success()
                    ->send();

                $action->cancelParentActions();
            });
    }

    /** Staff's theme cards on the Client form. */
    private static function cards(Closure $tenant): Grid
    {
        return Grid::make(['default' => 1, 'lg' => 2])
            ->schema(Theme::query()->ordered()->get()
                ->map(fn (Theme $theme): Component => self::card($theme, $tenant))
                ->all());
    }

    private static function card(Theme $theme, Closure $tenant): Section
    {
        $isCurrent = function (Component|Action $component) use ($theme, $tenant): bool {
            $client = $component->evaluate($tenant);

            return $client instanceof Tenant && self::currentThemeId($client) === $theme->id;
        };

        return Section::make($theme->name)
            ->key('theme-'.$theme->key)
            ->compact()
            ->extraAttributes(fn (Section $component): array => [
                'class' => $isCurrent($component) ? 'yc-theme-card yc-theme-card-current' : 'yc-theme-card',
            ])
            ->afterHeader([
                Text::make('Current theme')
                    ->badge()
                    ->color('success')
                    ->visible(fn (Text $component): bool => $isCurrent($component)),

                self::switchAction($theme, $tenant)
                    ->visible(fn (Action $action): bool => ! $isCurrent($action)),
            ])
            ->schema([View::make('filament.components.theme-preview')->viewData(['theme' => $theme, 'brand' => []])]);
    }

    private static function switchAction(Theme $theme, Closure $tenant): Action
    {
        $label = $theme->name;

        return Action::make(Str::camel('use_theme_'.$theme->key))
            ->label('Use '.$label)
            ->size('sm')
            ->requiresConfirmation()
            ->icon('heroicon-o-swatch')
            ->modalIcon('heroicon-o-swatch')
            ->modalWidth(Width::Large)
            ->modalHeading('Switch to '.$label.'?')
            ->modalDescription(null)
            ->modalContent(function (Action $action) use ($theme, $tenant) {
                $client = self::authorizedTenant($action->evaluate($tenant), false);

                return view('filament.components.theme-switch-confirm', [
                    'hidden' => app(ThemeSwitchPreview::class)->hiddenSections($client, $theme),
                ]);
            })
            ->modalSubmitActionLabel('Switch to '.$label)
            ->action(function (Action $action) use ($theme, $tenant, $label): void {
                $client = self::authorizedTenant($action->evaluate($tenant), false);

                // The Tenant updated hook clears the client's home cache after commit. associate()
                // keeps the loaded relation in step, so the page re-renders with the new theme.
                $client->theme()->associate($theme)->save();

                Notification::make()
                    ->title('Theme switched to '.$label)
                    ->success()
                    ->send();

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

    /** Card 10.12: the client's template step is open for the signed-in user (always for staff). */
    public static function templateOpen(mixed $tenant): bool
    {
        return $tenant instanceof Tenant && app(SetupEditing::class)->mayEdit(auth()->user(), $tenant, 'template');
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
