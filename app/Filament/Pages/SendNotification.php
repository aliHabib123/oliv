<?php

namespace App\Filament\Pages;

use App\Filament\Forms\Components\LinkPicker;
use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\TenantResource;
use App\Models\KnownCustomer;
use App\Models\LandingPage;
use App\Models\PushSend;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Commerce\CommerceManager;
use App\Services\Commerce\Data\Customer;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Push\PushAudience;
use App\Services\Push\PushSender;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions as SchemaActions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;

class SendNotification extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-bell';

    protected static string|\UnitEnum|null $navigationGroup = NavigationGroups::MARKETING;

    protected static ?string $navigationLabel = 'Push notifications';

    protected static ?int $navigationSort = 1;

    /** Client sidebar only; staff opening it keep the old behaviour. */
    public static function shouldRegisterNavigation(): bool
    {
        return NavigationGroups::isClient() && static::canAccess();
    }

    protected static ?string $title = 'Send Push Notification';

    public ?array $data = [];

    public ?Tenant $tenant = null;

    /**
     * Customers the picker's searches found in this client's store, id => label. Only the
     * server sets it, so a picked id must have come from this client's own search.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $customerLabels = [];

    public function mount(): void
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'hasAnyRole')) {
            abort(403);
        }

        if ($user->hasRole('super_admin')) {
            $this->redirect(TenantResource::getUrl());

            return;
        }

        $this->tenant = $this->resolveTenant();

        $this->form->fill([]);
    }

    public static function canAccess(): bool
    {
        /** @var Authenticatable|null $user */
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        if (method_exists($user, 'hasAnyRole')) {
            return $user->hasAnyRole(['owner', 'admin']);
        }

        return false;
    }

    protected function resolveTenant(): Tenant
    {
        /** @var Authenticatable $user */
        $user = auth()->user();

        if (! $user || ! method_exists($user, 'tenant')) {
            abort(403, 'Your account isn\'t linked to a client.');
        }

        /** @var Tenant|null $tenant */
        $tenant = $user->tenant;

        if (! $tenant) {
            abort(403, 'Your account isn\'t linked to a client.');
        }

        return $tenant;
    }

    public function send(): void
    {
        $data = $this->form->getState();

        if (! $this->tenant) {
            Notification::make()
                ->title('Error')
                ->body('Client not found')
                ->danger()
                ->send();

            return;
        }

        $target = $data['target'] ?? PushAudience::ALL_DEVICES;
        $options = ['customer_id' => $data['customer_id'] ?? null, 'days' => $data['days'] ?? null];

        if ($target === PushAudience::CUSTOMER && ! $this->customerLabel($options['customer_id'])) {
            Notification::make()
                ->title('Pick a customer')
                ->danger()
                ->send();

            return;
        }

        try {
            /** @var User $user */
            $user = auth()->user();

            $send = app(PushSender::class)->send(
                tenant: $this->tenant,
                sender: $user,
                target: $target,
                options: $options,
                title: $data['title'],
                message: $data['message'],
                data: $this->pushData($data['custom_data'] ?? null, $data['landing_page'] ?? null),
            );

            if (in_array($send->status, [PushSend::STATUS_SENT, PushSend::STATUS_PARTIAL, PushSend::STATUS_SENDING], true)) {
                match ($send->status) {
                    PushSend::STATUS_SENT => Notification::make()
                        ->title('Notification sent successfully')
                        ->body("Sent to {$send->recipients} device(s)")
                        ->success()
                        ->send(),
                    PushSend::STATUS_SENDING => Notification::make()
                        ->title('Notification is being sent')
                        ->body("Sending to {$send->device_count} device(s) in the background.")
                        ->success()
                        ->send(),
                    default => Notification::make()
                        ->title('Notification partly sent')
                        ->body("Sent to {$send->recipients} device(s). {$send->failed_count} of {$send->device_count} device(s) failed: ".($send->error ?? 'Unknown error'))
                        ->warning()
                        ->send(),
                };

                $this->form->fill([
                    'target' => $target,
                    'customer_id' => $data['customer_id'] ?? null,
                    'days' => $data['days'] ?? 30,
                    'title' => '',
                    'message' => '',
                    'landing_page' => null,
                    'custom_data' => '',
                ]);
            } elseif ($send->status === PushSend::STATUS_NO_DEVICES && $target === PushAudience::CUSTOMER) {
                Notification::make()
                    ->title('Nothing sent')
                    ->body('This customer isn\'t signed in to the app on any device.')
                    ->warning()
                    ->send();
            } else {
                Notification::make()
                    ->title('Failed to send notification')
                    ->body($send->status === PushSend::STATUS_NO_DEVICES ? 'No registered devices found' : ($send->error ?? 'Unknown error'))
                    ->danger()
                    ->send();
            }
        } catch (\Exception $e) {
            Notification::make()
                ->title('Error')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    /**
     * The push's data: the custom JSON, plus `link` holding the contract link {type: landing_page,
     * value: handle} as a JSON string when a landing page is picked (push data values are strings
     * on FCM; the app's AppLink.fromPushData reads it). Only this client's pages are taken.
     */
    private function pushData(?string $customData, ?string $landingPage): ?array
    {
        $data = filled($customData) ? json_decode($customData, true) : null;
        $data = is_array($data) ? $data : null;

        if ($this->tenant && filled($landingPage) && LandingPage::forTenant($this->tenant)->where('handle', $landingPage)->exists()) {
            $data = ['link' => json_encode(['type' => 'landing_page', 'value' => $landingPage])] + ($data ?? []);
        }

        return $data;
    }

    private function customerLabel(?string $customerId): ?string
    {
        if (! $this->tenant || blank($customerId)) {
            return null;
        }

        return $this->customerLabels[$customerId]
            ?? KnownCustomer::where('tenant_id', $this->tenant->id)->where('customer_id', $customerId)->first()?->label();
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->schema([
                Forms\Components\Select::make('target')
                    ->label('Send to')
                    ->options(PushAudience::TARGETS)
                    ->default(PushAudience::ALL_DEVICES)
                    ->required()
                    ->live()
                    ->helperText('Customer targets reach the devices of shoppers who are signed in to the app.')
                    ->columnSpanFull(),

                Forms\Components\Select::make('customer_id')
                    ->label('Customer')
                    ->placeholder('Search by email or name')
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search): array => $this->searchCustomers($search))
                    ->getOptionLabelUsing(fn (?string $value): ?string => $this->customerLabel($value))
                    ->visible(fn (Get $get): bool => $get('target') === PushAudience::CUSTOMER)
                    ->required(fn (Get $get): bool => $get('target') === PushAudience::CUSTOMER)
                    ->live()
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('days')
                    ->label('Ordered in the last (days)')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(PushAudience::MAX_DAYS)
                    ->default(30)
                    ->visible(fn (Get $get): bool => $get('target') === PushAudience::ORDERED_RECENTLY)
                    ->required(fn (Get $get): bool => $get('target') === PushAudience::ORDERED_RECENTLY)
                    ->live(debounce: 500)
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('title')
                    ->label('Notification Title')
                    ->required()
                    ->maxLength(255)
                    ->placeholder('e.g., New Sale Starting!')
                    ->columnSpanFull(),

                Forms\Components\Textarea::make('message')
                    ->label('Message')
                    ->required()
                    ->maxLength(500)
                    ->rows(4)
                    ->placeholder('e.g., Get 50% off on all items this weekend!')
                    ->columnSpanFull(),

                Forms\Components\Select::make('landing_page')
                    ->label('When tapped, open a landing page')
                    ->placeholder('Nothing (opens the app)')
                    ->options(fn (): array => $this->tenant ? LinkPicker::landingPagesOf($this->tenant) : [])
                    ->searchable()
                    ->native(false)
                    ->in(fn (): array => $this->tenant ? array_map('strval', array_keys(LinkPicker::landingPagesOf($this->tenant))) : [])
                    ->helperText('Shoppers who tap the notification see this page while it is published and inside its dates.')
                    ->columnSpanFull(),

                Forms\Components\Textarea::make('custom_data')
                    ->label('Custom Data (JSON)')
                    ->helperText('Optional JSON object sent with the notification, e.g. the link the app opens')
                    ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                        if (filled($value) && (! is_array($decoded = json_decode((string) $value, true)) || ($decoded !== [] && array_is_list($decoded)))) {
                            $fail('Custom data must be a JSON object, e.g. {"link": {"type": "product", "value": "123"}}.');
                        }
                    })
                    ->placeholder('{"link": {"type": "product", "value": "123"}}')
                    ->rows(3)
                    ->columnSpanFull(),

                Forms\Components\Placeholder::make('device_count')
                    ->label('Recipients')
                    ->content(fn (Get $get): string => $this->audienceSummary($get('target'), $get('customer_id'), $get('days')))
                    ->columnSpanFull(),
            ]);
    }

    /**
     * The client's store customers (all of them, not only app users), marked when none of
     * their devices is signed in to the app. Falls back to customers seen in the app when
     * the store can't be searched.
     *
     * @return array<string, string> customer id => "Name <email>", this client's customers only
     */
    private function searchCustomers(string $search): array
    {
        if (! $this->tenant || trim($search) === '') {
            return [];
        }

        try {
            $labels = collect(app(CommerceManager::class)->forTenant($this->tenant)->searchCustomers($search))
                ->mapWithKeys(fn (Customer $customer) => [$customer->id => self::label($customer)])
                ->all();
        } catch (CommerceException $e) {
            Log::warning('SendNotification: store customer search failed, using customers seen in the app', [
                'tenant_id' => $this->tenant->id,
                'error' => $e->getMessage(),
            ]);

            $labels = KnownCustomer::search($this->tenant, $search);
        }

        $reachable = app(PushAudience::class)->customersWithDevices($this->tenant, array_map('strval', array_keys($labels)));

        foreach ($labels as $id => $label) {
            $labels[$id] = in_array((string) $id, $reachable, true) ? $label : "{$label} (no device)";
        }

        $this->customerLabels = array_slice(array_replace($this->customerLabels, $labels), -200, null, true);

        return $labels;
    }

    private static function label(Customer $customer): string
    {
        $name = trim("{$customer->firstName} {$customer->lastName}");
        $contact = $customer->email !== '' ? $customer->email : $customer->phone;

        return match (true) {
            $name !== '' && $contact !== null => "{$name} <{$contact}>",
            $name !== '' => $name,
            default => $contact ?? $customer->id,
        };
    }

    private function audienceSummary(?string $target, ?string $customerId, mixed $days): string
    {
        if (! $this->tenant) {
            return '0 devices';
        }

        $target ??= PushAudience::ALL_DEVICES;

        if ($target === PushAudience::CUSTOMER && ! $this->customerLabel($customerId)) {
            return 'Pick a customer';
        }

        try {
            $audience = app(PushAudience::class)->count($this->tenant, $target, ['customer_id' => $customerId, 'days' => $days]);
        } catch (\InvalidArgumentException $e) {
            return $e->getMessage();
        }

        if ($target === PushAudience::ALL_DEVICES) {
            return $audience['devices'].' device(s) will receive this notification';
        }

        if ($target === PushAudience::CUSTOMER && $audience['devices'] === 0) {
            return 'This customer isn\'t signed in to the app on any device, so nothing will be sent';
        }

        return "{$audience['customers']} customer(s) on {$audience['devices']} device(s) will receive this notification";
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                $this->getFormContentComponent(),
            ]);
    }

    public function getFormContentComponent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('send')
            ->footer([
                SchemaActions::make($this->getFormActions())
                    ->key('form-actions'),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getSendAction(),
        ];
    }

    protected function getSendAction(): Action
    {
        return Action::make('send')
            ->label('Send Notification')
            ->icon('heroicon-o-paper-airplane')
            ->submit('send');
    }
}
