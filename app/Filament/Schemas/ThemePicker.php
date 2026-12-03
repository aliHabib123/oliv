<?php

namespace App\Filament\Schemas;

use App\Models\Tenant;
use App\Models\Theme;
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
 * Theme picker (card 2.3), staff only: shown on the Client edit form (card 3.17 took it off
 * the client's Branding page). Clients never see theme names or switch actions, and the
 * switch action rejects anyone who isn't staff, so it can't be called through Livewire.
 *
 * Each theme shows a preview (colors, fonts, sections it offers). Switching goes through a
 * confirm modal listing the sections the new theme would hide. Nothing is deleted: the
 * Tenant hook bumps the home cache and HomeScreenService filters at serve time.
 */
class ThemePicker
{
    /**
     * @param  Closure(): ?Tenant  $tenant  Evaluated by Filament, so it may ask for $record.
     */
    public static function make(Closure $tenant): Section
    {
        $themes = Theme::query()->orderBy('id')->get();

        return Section::make('Theme')
            ->description('Sets the client\'s app colors, fonts and the sections their home screen can use. Switching never deletes anything: sections the new theme doesn\'t use are hidden, and come back if you switch back.')
            ->visible(fn (): bool => self::isStaff())
            ->schema([
                Grid::make(['default' => 1, 'lg' => 2])
                    ->schema($themes->map(fn (Theme $theme): Component => self::card($theme, $tenant))->all()),
            ]);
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
            ->schema([
                View::make('filament.components.theme-preview')
                    ->viewData(['theme' => $theme]),
            ]);
    }

    private static function switchAction(Theme $theme, Closure $tenant): Action
    {
        return Action::make(Str::camel('use_theme_'.$theme->key))
            ->label('Use '.$theme->name)
            ->size('sm')
            ->requiresConfirmation()
            ->icon('heroicon-o-swatch')
            ->modalIcon('heroicon-o-swatch')
            ->modalWidth(Width::Large)
            ->modalHeading('Switch to '.$theme->name.'?')
            ->modalDescription(null)
            ->modalContent(function (Action $action) use ($theme, $tenant) {
                $client = self::authorizedTenant($action->evaluate($tenant));

                return view('filament.components.theme-switch-confirm', [
                    'theme' => $theme,
                    'current' => $client->theme ?? Theme::default(),
                    'hidden' => app(ThemeSwitchPreview::class)->hiddenSections($client, $theme),
                ]);
            })
            ->modalSubmitActionLabel('Switch to '.$theme->name)
            ->action(function (Action $action) use ($theme, $tenant): void {
                $client = self::authorizedTenant($action->evaluate($tenant));

                // The Tenant updated hook clears the client's home cache after commit.
                $client->update(['theme_id' => $theme->id]);

                Notification::make()
                    ->title('Theme switched to '.$theme->name)
                    ->success()
                    ->send();
            });
    }

    public static function currentThemeId(Tenant $tenant): ?int
    {
        return $tenant->theme_id ?? Theme::default()?->id;
    }

    public static function isStaff(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    /** Only staff switch themes, for any client. */
    private static function authorizedTenant(mixed $tenant): Tenant
    {
        abort_unless($tenant instanceof Tenant && self::isStaff(), 403);

        return $tenant;
    }
}
