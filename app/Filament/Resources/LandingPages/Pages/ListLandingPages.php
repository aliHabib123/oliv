<?php

namespace App\Filament\Resources\LandingPages\Pages;

use App\Filament\Resources\LandingPages\LandingPageResource;
use App\Filament\Resources\TenantResource;
use App\Models\LandingPage;
use App\Services\ClientLanguages;
use App\Services\LandingPages\InvalidLandingPageException;
use App\Services\LandingPages\LandingPagePublisher;
use App\Services\LandingPages\LandingPageValidator;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Str;

/**
 * The client's landing pages. "New landing page" asks for a title and a link, then opens the editor.
 */
class ListLandingPages extends ListRecords
{
    protected static string $resource = LandingPageResource::class;

    protected ?string $subheading = 'Pages for events and sales: a banner, sections and the products you pick. Link to them from your home screen, other pages or push notifications.';

    public static function canAccess(array $parameters = []): bool
    {
        return LandingPageResource::canAccess();
    }

    public function mount(): void
    {
        // Staff edit a client's content from the Clients list, like the Home screen.
        if (LandingPageResource::isStaff()) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        parent::mount();
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->newPageAction(),
        ];
    }

    public function newPageAction(): Action
    {
        $tenant = LandingPageResource::tenant();

        return Action::make('newPage')
            ->label('New landing page')
            ->icon('heroicon-o-plus')
            ->visible($tenant !== null)
            ->modalHeading('New landing page')
            ->modalDescription('You can change both later. Pages stay hidden from shoppers until you publish them.')
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Create and edit')
            ->schema([
                TextInput::make('title')
                    ->label('Title')
                    ->helperText($tenant && count($tenant->contentLanguages()) > 1
                        ? 'In '.$tenant->contentLanguages()[0]['name'].'. You can add the other languages in the editor.'
                        : 'Shown at the top of the page in the app.')
                    ->placeholder('Back to school')
                    ->required()
                    ->maxLength(255)
                    ->extraInputAttributes($tenant ? ['dir' => ClientLanguages::direction($tenant->defaultLanguage()), 'lang' => $tenant->defaultLanguage()] : [])
                    ->live(onBlur: true)
                    ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                        // Follow the title until the client types their own link.
                        if (blank($get('handle')) || $get('handle') === self::handleFrom($old)) {
                            $set('handle', self::handleFrom($state));
                        }
                    }),
                TextInput::make('handle')
                    ->label('Link')
                    ->helperText('How your home screen and notifications point to this page. Lowercase letters, numbers and dashes.')
                    ->placeholder('back-to-school')
                    ->required()
                    ->maxLength(LandingPage::HANDLE_MAX)
                    ->extraInputAttributes(['class' => 'yc-landing-handle', 'dir' => 'ltr'])
                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($tenant): void {
                        if ($tenant && is_string($value) && ($errors = app(LandingPageValidator::class)->handleErrors(trim($value), $tenant)) !== []) {
                            $fail($errors[0]['message']);
                        }
                    }),
            ])
            ->action(function (array $data, Action $action) use ($tenant): void {
                try {
                    $page = app(LandingPagePublisher::class)->start($tenant, (string) $data['handle'], [$tenant->defaultLanguage() => $data['title']]);
                } catch (InvalidLandingPageException $exception) {
                    Notification::make()->danger()->title('The page wasn’t created')->body($exception->getMessage())->send();
                    $action->halt();

                    return;
                }

                $this->redirect(LandingPageResource::getUrl('edit', ['record' => $page]));
            });
    }

    /** "Back to School!" → "back-to-school"; empty when nothing usable is left (e.g. Arabic only). */
    public static function handleFrom(?string $title): string
    {
        return trim(Str::limit(Str::slug((string) $title), LandingPage::HANDLE_MAX, ''), '-');
    }
}
