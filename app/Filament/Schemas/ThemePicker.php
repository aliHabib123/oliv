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
 * Theme picker (card 2.3), used in Branding (client) and on the Client edit form (staff).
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
            ->description('Sets the app\'s colors, fonts and the sections your home screen can use. Switching never deletes anything: sections the new theme doesn\'t use are hidden, and come back if you switch back.')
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

    /** Staff may switch any client; everyone else only their own. */
    private static function authorizedTenant(mixed $tenant): Tenant
    {
        $user = auth()->user();

        abort_unless($tenant instanceof Tenant && $user !== null, 403);
        abort_unless($user->hasRole('super_admin') || (int) $user->tenant_id === (int) $tenant->id, 403);

        return $tenant;
    }
}
