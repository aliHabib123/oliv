<?php

namespace App\Filament\Concerns;

use App\Models\ClientMessage;
use App\Models\ClientRequest;
use App\Models\ClientThread;
use App\Models\Tenant;
use App\Services\Messages\MessageAttachments;
use App\Services\Messages\MessageThread;
use App\Support\ClientTime;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Illuminate\Support\Arr;
use InvalidArgumentException;

/**
 * Card 10.6: a client's message thread on a page: the messages (polled for new ones), open
 * requests, and a box to write with files. Used by the client's Messages page and the staff
 * Messages tab on the client (each says whose thread it is, threadTenant()). Opening or refreshing
 * the thread marks it read for the signed-in user's side.
 */
trait ShowsMessages
{
    /** How many of the latest messages the page shows. */
    public const SHOWN = 100;

    public ?array $data = [];

    abstract protected function threadTenant(): Tenant;

    public function mountShowsMessages(): void
    {
        $this->form->fill(['body' => $this->draftMessage()]);
    }

    /** What the message box starts with (card 10.12: "Ask for a change" names the Setup step). */
    protected function draftMessage(): ?string
    {
        return null;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Textarea::make('body')
                    ->label('Message')
                    ->rows(3)
                    ->maxLength(MessageThread::MAX_LENGTH),
                self::filesField('files'),
            ]);
    }

    /** Images or PDFs, checked again by their contents when sent (MessageAttachments). */
    public static function filesField(string $name): FileUpload
    {
        return FileUpload::make($name)
            ->label('Files (images or PDF, up to 10 MB each)')
            ->multiple()
            ->maxFiles(MessageAttachments::MAX_FILES)
            ->maxSize(MessageAttachments::MAX_KB)
            ->acceptedFileTypes(array_keys(MessageAttachments::TYPES))
            ->storeFiles(false);
    }

    public function send(): void
    {
        $state = $this->form->getState();

        try {
            app(MessageThread::class)->post($this->threadTenant(), auth()->user(), $state['body'] ?? null, array_values(Arr::wrap($state['files'] ?? [])));
        } catch (InvalidArgumentException $e) {
            Notification::make()->danger()->title('Not sent')->body($e->getMessage())->send();

            return;
        }

        $this->form->fill();
        Notification::make()->success()->title('Message sent')->send();
    }

    /** @return array<string, mixed> */
    protected function threadViewData(): array
    {
        $tenant = $this->threadTenant();
        $user = auth()->user();
        $staffView = MessageThread::side($user) === ClientThread::STAFF;

        ClientThread::for($tenant->id)->markRead(MessageThread::side($user));

        $messages = ClientMessage::with(['attachments', 'user.roles', 'request'])
            ->where('tenant_id', $tenant->id)
            ->latest('id')
            ->limit(self::SHOWN)
            ->get()
            ->reverse()
            ->values();

        return [
            'messages' => $messages->map(fn (ClientMessage $message): array => [
                'id' => $message->id,
                'mine' => $message->from_staff === $staffView,
                'fromStaff' => $message->from_staff,
                'author' => $message->from_staff
                    ? ($staffView ? ($message->user?->name ?? 'YottoCode') : 'YottoCode')
                    : ($message->user?->name ?? $tenant->name),
                'date' => ClientTime::format($message->created_at, $tenant->timezoneName()),
                'body' => $message->body,
                'request' => $message->request ? [
                    'asks' => $message->from_staff,
                    'kind' => $message->request->kind,
                    'status' => $message->request->status,
                ] : null,
                'attachments' => $message->attachments->map(fn ($attachment): array => [
                    'name' => $attachment->name,
                    'url' => $attachment->url(),
                    'image' => $attachment->isImage(),
                    'size' => number_format($attachment->size / 1024 / 1024, 1).' MB',
                ])->all(),
            ])->all(),
            'requests' => ClientRequest::open()->where('tenant_id', $tenant->id)->orderBy('id')->get(),
        ];
    }
}
