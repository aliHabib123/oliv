<?php

namespace App\Filament\Resources\TenantResource\Pages;

use App\Filament\Concerns\ShowsMessages;
use App\Filament\Resources\TenantResource;
use App\Filament\Schemas\SetupReopenSteps;
use App\Models\ClientRequest;
use App\Models\ClientThread;
use App\Models\Tenant;
use App\Services\Messages\ClientRequests;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use InvalidArgumentException;

/**
 * Card 10.6: the Messages tab on a client, staff only: the client's thread, "Ask for information"
 * (a text answer or a file; ClientRequests moves the platforms on their way to the stores to Needs
 * your action while it is open) and closing a request that is no longer needed.
 */
class ClientMessages extends Page
{
    use InteractsWithRecord;
    use ShowsMessages;

    protected static string $resource = TenantResource::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationLabel = 'Messages';

    protected static ?string $title = 'Messages';

    protected string $view = 'filament.resources.tenant-resource.pages.client-messages';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->mountShowsMessages();
    }

    public static function canAccess(array $parameters = []): bool
    {
        return TenantResource::isStaff();
    }

    public function getTitle(): string
    {
        return 'Messages: '.$this->getRecord()->name;
    }

    public static function getNavigationBadge(): ?string
    {
        return null;
    }

    protected function threadTenant(): Tenant
    {
        /** @var Tenant */
        return $this->getRecord();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('askForInformation')
                ->label('Ask for information')
                ->icon('heroicon-o-question-mark-circle')
                ->authorize(fn (): bool => TenantResource::isStaff())
                ->modalHeading('Ask the client for information')
                ->modalDescription('The client sees it at the top of their Messages. While it is open, the platforms on their way to the stores show Needs your action with your question; they move back once it is answered or closed. Before the client submits their app, the status doesn\'t change.')
                ->modalSubmitActionLabel('Send request')
                ->schema([
                    Radio::make('kind')
                        ->label('The client answers with')
                        ->options([ClientRequest::KIND_ANSWER => 'A text answer', ClientRequest::KIND_FILE => 'A file'])
                        ->default(ClientRequest::KIND_ANSWER)
                        ->required(),
                    Textarea::make('question')
                        ->label('What the client needs to send')
                        ->helperText('Shown to the client word for word, e.g. "Upload a 1024 px app icon".')
                        ->rows(3)
                        ->maxLength(ClientRequests::MAX_LENGTH)
                        ->required(),
                    // Card 10.12: after submitting, Setup is closed; these steps open until the request is answered or closed.
                    SetupReopenSteps::field(),
                ])
                ->action(function (array $data): void {
                    try {
                        app(ClientRequests::class)->open($this->threadTenant(), auth()->user(), (string) $data['kind'], (string) $data['question'], array_values((array) ($data['reopen_steps'] ?? [])));
                    } catch (InvalidArgumentException $e) {
                        Notification::make()->danger()->title('Not sent')->body($e->getMessage())->send();

                        return;
                    }

                    Notification::make()->success()->title('Request sent')->send();
                }),
        ];
    }

    public function cancelRequestAction(): Action
    {
        return Action::make('cancelRequest')
            ->label('Close request')
            ->icon('heroicon-m-x-mark')
            ->color('gray')
            ->size('sm')
            ->authorize(fn (): bool => TenantResource::isStaff())
            ->requiresConfirmation()
            ->modalHeading('Close this request?')
            ->modalDescription('The client no longer needs to answer it. Platforms it put at Needs your action move back.')
            ->action(function (array $arguments): void {
                $request = ClientRequest::where('tenant_id', $this->threadTenant()->id)->whereKey((int) ($arguments['request'] ?? 0))->first();

                try {
                    abort_if($request === null, 404);
                    app(ClientRequests::class)->cancel($request, auth()->user());
                } catch (InvalidArgumentException $e) {
                    Notification::make()->warning()->title('Not closed')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('Request closed')->send();
            });
    }

    protected function getViewData(): array
    {
        return [...$this->threadViewData(), 'answerable' => false, 'staff' => true];
    }

    /** Staff's unread count for this client (the tab's badge). */
    public static function unreadFor(Tenant $tenant): int
    {
        return ClientThread::where('tenant_id', $tenant->id)->first()?->unreadFor(ClientThread::STAFF) ?? 0;
    }
}
