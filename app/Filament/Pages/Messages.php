<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\ShowsMessages;
use App\Filament\Widgets\Concerns\OverviewAccess;
use App\Models\ClientMessage;
use App\Models\ClientRequest;
use App\Models\ClientThread;
use App\Models\Tenant;
use App\Services\Messages\ClientRequests;
use App\Services\Messages\MessageThread;
use App\Services\Setup\SetupEditing;
use App\Services\Setup\SetupStepAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use Livewire\Attributes\Url;

/**
 * Messages (card 10.6): the client's thread with YottoCode. Every client role (owner, admin,
 * editor) reads and writes; files are images or PDFs. Staff's open requests show at the top with
 * an Answer button (a text answer or a file). The sidebar item counts unread messages from us.
 */
class Messages extends Page
{
    use ShowsMessages;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-chat-bubble-left-right';

    protected static ?string $navigationLabel = 'Messages';

    protected static ?string $title = 'Messages';

    protected static ?string $slug = 'messages';

    /** Card 10.12: right under Overview (-2), above the groups. */
    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.messages';

    public static function canAccess(): bool
    {
        return OverviewAccess::canSeeLiveContent();
    }

    /**
     * Card 10.12: "Ask for a change" on a Setup step sent to YottoCode opens this page with the step
     * named (?change=branding): the message box starts with a line naming it.
     */
    #[Url(as: 'change', history: false)]
    public ?string $change = null;

    protected function draftMessage(): ?string
    {
        return is_string($this->change) && SetupEditing::lockable($this->change) ? SetupStepAccess::askLine($this->change) : null;
    }

    public function getSubheading(): ?string
    {
        return 'Write to YottoCode about your app. We usually answer within one working day, and email you when we write.';
    }

    public static function getNavigationBadge(): ?string
    {
        if (! self::canAccess()) {
            return null;
        }

        $tenantId = (int) auth()->user()->tenant_id;
        $unread = ClientThread::where('tenant_id', $tenantId)->first()?->unreadFor(ClientThread::CLIENT)
            ?? ClientMessage::where('tenant_id', $tenantId)->where('from_staff', true)->count();
        $open = ClientRequest::open()->where('tenant_id', $tenantId)->count();
        $count = max($unread, $open);

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Unread messages or open requests from YottoCode';
    }

    protected function threadTenant(): Tenant
    {
        return OverviewAccess::tenant();
    }

    /** Answer an open request: a text answer, or the file we asked for. */
    public function answerRequestAction(): Action
    {
        return Action::make('answerRequest')
            ->label('Answer')
            ->icon('heroicon-m-arrow-uturn-left')
            ->extraAttributes(fn (array $arguments): array => ['aria-label' => 'Answer: '.$this->request($arguments)?->question])
            ->modalHeading('Answer YottoCode')
            ->modalDescription(fn (array $arguments): ?string => $this->request($arguments)?->question)
            ->modalSubmitActionLabel('Send answer')
            ->schema(fn (array $arguments): array => [
                Textarea::make('answer')
                    ->label($this->request($arguments)?->kind === ClientRequest::KIND_FILE ? 'Message (optional)' : 'Your answer')
                    ->rows(4)
                    ->maxLength(MessageThread::MAX_LENGTH)
                    ->required($this->request($arguments)?->kind === ClientRequest::KIND_ANSWER),
                self::filesField('files')
                    ->required($this->request($arguments)?->kind === ClientRequest::KIND_FILE),
            ])
            ->action(function (array $arguments, array $data): void {
                $request = $this->request($arguments);

                if ($request === null) {
                    Notification::make()->warning()->title('Already answered')->body('This request is closed. Reload the page.')->send();

                    return;
                }

                try {
                    app(ClientRequests::class)->answer($request, auth()->user(), $data['answer'] ?? null, array_values(Arr::wrap($data['files'] ?? [])));
                } catch (InvalidArgumentException $e) {
                    Notification::make()->danger()->title('Not sent')->body($e->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('Answer sent')->body('Thanks. We take it from here.')->send();
            });
    }

    /** One of this client's open requests (never another client's). */
    private function request(array $arguments): ?ClientRequest
    {
        return ClientRequest::open()
            ->where('tenant_id', OverviewAccess::tenant()->id)
            ->whereKey((int) ($arguments['request'] ?? 0))
            ->first();
    }

    protected function getViewData(): array
    {
        return [...$this->threadViewData(), 'answerable' => true, 'staff' => false];
    }
}
