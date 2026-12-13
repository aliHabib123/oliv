<?php

namespace App\Filament\Resources\LandingPages;

use App\Models\LandingPage;
use App\Services\LandingPages\InvalidLandingPageException;
use App\Services\LandingPages\LandingPagePublisher;
use App\Services\LandingPages\LandingPageReferences;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Js;

/**
 * Actions on a landing page shared by the list and the editor: copy link, publish, unpublish and
 * delete, with the wording the client sees. Their record is the table row, or the editor's page.
 * $after runs after a change (the editor reloads itself).
 */
final class LandingPageActions
{
    public static function copyLink(): Action
    {
        return Action::make('copyLink')
            ->label('Copy link')
            ->icon('heroicon-o-clipboard-document')
            ->color('gray')
            ->alpineClickHandler(fn (LandingPage $record): string => 'window.navigator.clipboard.writeText('.Js::from($record->handle).');'
                .' new FilamentNotification().title('.Js::from('Link copied').').success().send()');
    }

    /**
     * Publish from the list: checked like the editor's Publish; problems send the client to the editor.
     *
     * @param  \Closure(): void|null  $after
     */
    public static function publish(?\Closure $after = null): Action
    {
        return Action::make('publish')
            ->label('Publish')
            ->icon('heroicon-o-arrow-up-tray')
            ->color('primary')
            ->visible(fn (LandingPage $record): bool => ! $record->isPublished() || $record->hasDraft())
            ->requiresConfirmation()
            ->modalHeading('Publish this landing page?')
            ->modalDescription(fn (LandingPage $record): string => $record->wasEverPublished() && $record->hasDraft()
                ? 'Shoppers will see your latest saved changes.'
                : 'Shoppers can open it from your links, within its dates.')
            ->modalSubmitActionLabel('Publish')
            ->action(function (LandingPage $record) use ($after): void {
                if (self::doPublish($record) && $after) {
                    $after();
                }
            });
    }

    public static function doPublish(LandingPage $record): bool
    {
        try {
            $published = app(LandingPagePublisher::class)->publish($record);
        } catch (InvalidLandingPageException $exception) {
            Notification::make()
                ->danger()
                ->title('This page can’t be published yet')
                ->body($exception->errors[0]['message'].' Open the page to fix it.')
                ->persistent()
                ->send();

            return false;
        }

        if (! $published) {
            Notification::make()->info()->title('Nothing to publish')->body('Shoppers already see this version.')->send();

            return false;
        }

        $record->refresh();

        Notification::make()
            ->success()
            ->title('Landing page published')
            ->body(LandingPageStatus::of($record) === LandingPageStatus::SCHEDULED
                ? 'It goes live on its start date.'
                : 'Shoppers can open it within a few minutes.')
            ->send();

        return true;
    }

    /**
     * @param  \Closure(): void|null  $after
     */
    public static function unpublish(?\Closure $after = null): Action
    {
        return Action::make('unpublish')
            ->label('Unpublish')
            ->icon('heroicon-o-eye-slash')
            ->color('gray')
            ->visible(fn (LandingPage $record): bool => $record->isPublished())
            ->requiresConfirmation()
            ->modalHeading('Unpublish this landing page?')
            ->modalDescription(fn (LandingPage $record): string => self::linksNote($record, 'Shoppers can’t open it anymore; links to it show “no longer available”.')
                .' Its content is kept, so you can publish it again.')
            ->modalSubmitActionLabel('Unpublish')
            ->action(function (LandingPage $record) use ($after): void {
                app(LandingPagePublisher::class)->unpublish($record);

                Notification::make()->success()->title('Landing page unpublished')->body('Shoppers can’t open it anymore.')->send();

                if ($after) {
                    $after();
                }
            });
    }

    /**
     * @param  \Closure(): void|null  $after
     */
    public static function delete(?\Closure $after = null): Action
    {
        return Action::make('delete')
            ->label('Delete')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Delete this landing page?')
            ->modalDescription(fn (LandingPage $record): string => self::linksNote($record, 'Links to it stop working.').' This can’t be undone.')
            ->modalSubmitActionLabel('Delete')
            ->action(function (LandingPage $record) use ($after): void {
                $record->delete();

                Notification::make()->success()->title('Landing page deleted')->send();

                if ($after) {
                    $after();
                }
            });
    }

    /**
     * "Linked from Home screen: Default tab. Links to it stop working." or the general line.
     */
    public static function linksNote(LandingPage $record, string $effect): string
    {
        $places = app(LandingPageReferences::class)->of($record);

        if ($places === []) {
            return $effect.' Check push notifications you sent that open it.';
        }

        return 'Linked from '.implode(', ', $places).'. '.$effect.' Update those links, and check push notifications you sent that open it.';
    }
}
