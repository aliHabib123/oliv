<?php

namespace App\Filament\Resources;

use App\Enums\AppStatus;
use App\Filament\Resources\TenantResource\Pages;
use App\Filament\Schemas\AppAssetsSettings;
use App\Filament\Schemas\AppStatusSettings;
use App\Filament\Schemas\FirebaseSettings;
use App\Filament\Schemas\ShopifyConnection;
use App\Filament\Schemas\StoreInviteSettings;
use App\Filament\Schemas\ThemePicker;
use App\Models\Tenant;
use App\Services\Billing\ClientStatus;
use App\Services\ClientLanguages;
use App\Services\Commerce\Exceptions\CommerceException;
use App\Services\Shopify\ShopifyConnectFlow;
use BackedEnum;
use Closure;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class TenantResource extends Resource
{
    protected static ?string $model = Tenant::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?int $navigationSort = -1;

    // On screen a tenant is a "Client"; the model and table keep the Tenant name.
    protected static ?string $modelLabel = 'client';

    protected static ?string $pluralModelLabel = 'clients';

    protected static ?string $slug = 'clients';

    public static function form(Schema $schema): Schema
    {
        return $schema->schema([
            Forms\Components\TextInput::make('name')
                ->required()
                ->maxLength(255),

            Forms\Components\TextInput::make('app_key')
                ->label('App Key (X-App-Key)')
                ->disabled()
                ->dehydrated(false)
                ->helperText('Public key the mobile app sends with every request; generated automatically.')
                ->columnSpanFull(),

            // Staff-only (card 3.14 QA): the domain decides which client a signed Shopify webhook
            // (including shop/redact) applies to. Clients see it read-only.
            Forms\Components\TextInput::make('shopify_shop_domain')
                ->label('Shopify shop domain')
                ->maxLength(255)
                ->disabled(fn (): bool => ! static::isStaff())
                ->dehydrated(fn (): bool => static::isStaff())
                // Card 10.12 QA: stored as the connect flow stores it ("acme.myshopify.com"), so every check compares like with like.
                ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? ShopifyConnectFlow::canonicalDomain($state) : null)
                ->rule(fn (Get $get, ?Tenant $record) => static::uniqueActiveShopDomain($get, $record)),

            // Shopify keys and the client's status are staff-only: hidden (and so never saved)
            // for the client's own users. See also EditTenant::mutateFormDataBeforeSave().
            Text::make('Your Shopify keys and account status are managed by YottoCode. Contact support to change them.')
                ->visible(fn (): bool => ! static::isStaff())
                ->columnSpanFull(),

            Forms\Components\Textarea::make('shopify_storefront_token')
                ->label('Shopify Storefront API token')
                ->visible(fn (): bool => static::isStaff())
                ->columnSpanFull(),

            Forms\Components\Textarea::make('shopify_admin_token')
                ->label('Shopify Admin API token (auto-managed)')
                ->helperText('Auto-refreshed using client credentials. Leave empty if using OAuth.')
                ->columnSpanFull()
                ->visible(fn (): bool => static::isStaff())
                ->disabled(),

            Forms\Components\TextInput::make('shopify_client_id')
                ->label('Shopify App Client ID')
                ->helperText('From your Shopify app credentials')
                ->columnSpanFull(),

            Forms\Components\TextInput::make('shopify_client_secret')
                ->label('Shopify App Client Secret')
                ->helperText('From the client\'s own Shopify app. Cleared when the client connects through onboarding (our app).')
                ->password()
                ->visible(fn (): bool => static::isStaff())
                ->columnSpanFull(),

            // Card 6.9: billing statuses follow Stripe; staff only suspend or resume (EditTenant checks it again).
            Forms\Components\Select::make('status')
                ->options(fn (?Tenant $record): array => ClientStatus::staffOptions($record))
                // The status the form opened with stays valid: saved untouched, it is not written (EditTenant).
                ->in(fn (?Tenant $record, $livewire): array => [...array_keys(ClientStatus::staffOptions($record)), ...array_filter([$livewire->statusOnOpen ?? null])])
                ->default('active')
                ->selectablePlaceholder(false)
                ->helperText('Waiting for payment, past due and cancelled follow Stripe. Suspend stops the app; resuming returns the client to its billing status.')
                ->visible(fn (): bool => static::isStaff())
                ->required(),

            // Card 3.18, staff-only: the languages the client's content is written in (ClientLanguages).
            // Card 9.2: the client switches them on and off on Settings > Languages; staff keep this.
            Forms\Components\Select::make('languages')
                ->label('Content languages')
                ->multiple()
                ->options(fn (?Tenant $record): array => ClientLanguages::options($record))
                ->required()
                ->live()
                ->helperText('The languages the app offers. The client turns them on and off on Settings > Languages. Every text is written in these; shoppers pick one in the app. Text in a language that is turned off is kept.')
                ->hintAction(
                    Actions\Action::make('languagesFromStore')
                        ->label('Use the store\'s languages')
                        ->visible(fn (): bool => static::isStaff())
                        ->authorize(fn (): bool => static::isStaff())
                        ->action(fn (Tenant $record, Set $set) => static::languagesFromStore($record, $set)),
                )
                ->visible(fn (): bool => static::isStaff())
                ->hiddenOn('create'),

            Forms\Components\Select::make('default_language')
                ->label('Default language')
                ->options(fn (Get $get, ?Tenant $record): array => array_intersect_key(ClientLanguages::options($record), array_flip((array) $get('languages'))))
                ->in(fn (Get $get): array => (array) $get('languages'))
                ->required()
                ->helperText('Every text needs this language; the app falls back to it. After a change, texts the client wrote without it must be filled in before their next save or publish of the Home screen, Welcome screens or Store details.')
                ->visible(fn (): bool => static::isStaff())
                ->hiddenOn('create'),

            ThemePicker::make(fn (?Tenant $record): ?Tenant => $record)
                ->hiddenOn('create')
                ->columnSpanFull(),

            // Card 6.3, staff-only here (clients reconnect from Store details): state and "Reconnect Shopify".
            ShopifyConnection::make(fn (?Tenant $record): ?Tenant => $record, fn (?Tenant $record): string => static::getUrl('edit', ['record' => $record]))
                ->visible(fn (string $operation): bool => static::isStaff() && $operation === 'edit')
                ->columnSpanFull(),

            // Card 3.20, staff-only: the client's Firebase project for push.
            FirebaseSettings::make(),

            // Card 10.2, staff-only: the client's Apple and Google invites, accepted or sent back.
            StoreInviteSettings::make(),

            // Card 5.1, staff-only: the client's app icon and splash for its app build.
            AppAssetsSettings::make(),

            // Card 5.3, staff-only: where the client's app is on its way to the stores.
            AppStatusSettings::make(),

            Forms\Components\Repeater::make('home_layout')
                ->label('Home screen banners')
                ->hiddenLabel()
                ->schema([
                    Forms\Components\Hidden::make('type')
                        ->default('banner'),

                    Forms\Components\TextInput::make('title')
                        ->label('Title')
                        ->maxLength(255),

                    Forms\Components\TextInput::make('subtitle')
                        ->label('Subtitle')
                        ->maxLength(255),

                    Forms\Components\TextInput::make('image_url')
                        ->label('Image URL')
                        ->maxLength(2048),

                    Forms\Components\TextInput::make('cta_label')
                        ->label('CTA label')
                        ->maxLength(255),

                    Forms\Components\Select::make('cta_target_type')
                        ->label('CTA target type')
                        ->options([
                            'none' => 'None',
                            'product' => 'Product',
                            'brand' => 'Brand',
                            'category' => 'Category',
                            'url' => 'URL',
                        ])
                        ->default('none'),

                    Forms\Components\TextInput::make('cta_target_id')
                        ->label('CTA target ID')
                        ->maxLength(255)
                        ->visible(fn (callable $get): bool => in_array($get('cta_target_type'), ['product', 'brand', 'category'], true)),

                    Forms\Components\TextInput::make('cta_target_url')
                        ->label('CTA target URL')
                        ->maxLength(2048)
                        ->visible(fn (callable $get): bool => $get('cta_target_type') === 'url'),
                ])
                ->orderable()
                ->collapsible()
                ->defaultItems(0)
                ->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('id')
                    ->sortable(),

                Tables\Columns\TextColumn::make('name')
                    ->sortable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('app_key')
                    ->label('App Key')
                    ->copyable()
                    ->limit(20),

                Tables\Columns\TextColumn::make('shopify_shop_domain')
                    ->label('Shopify Domain')
                    ->sortable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->formatStateUsing(fn (string $state, Tenant $record): string => ClientStatus::label($record, $state))
                    ->color(fn (string $state): string => ClientStatus::COLORS[$state] ?? 'gray'),

                Tables\Columns\TextColumn::make('app_status')
                    ->label('App')
                    ->badge()
                    ->formatStateUsing(fn (AppStatus $state): string => $state->label())
                    ->color(fn (AppStatus $state): string => $state->color()),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->filters([
                //
            ])
            ->actions([
                Actions\EditAction::make(),
            ])
            ->bulkActions([
                Actions\BulkActionGroup::make([
                    // TenantPolicy::deleteAny also guards this; staff only.
                    Actions\DeleteBulkAction::make()
                        ->authorize(fn (): bool => static::isStaff()),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            TenantResource\RelationManagers\AddonPurchasesRelationManager::class,
            TenantResource\RelationManagers\HomeTabsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListTenants::route('/'),
            'create' => Pages\CreateTenant::route('/create'),
            'edit' => Pages\EditTenant::route('/{record}/edit'),
            // Card 10.6: the client's message thread, staff only.
            'messages' => Pages\ClientMessages::route('/{record}/messages'),
            // Card 10.9: the client's optional store listing, staff only.
            'store-listing' => Pages\ClientStoreListing::route('/{record}/store-listing'),
        ];
    }

    /** Card 10.6: staff switch between the client, its messages and (card 10.9) its store listing; clients see no tabs. */
    public static function getRecordSubNavigation(Page $page): array
    {
        if (! static::isStaff()) {
            return [];
        }

        $items = $page->generateNavigationItems([Pages\EditTenant::class, Pages\ClientMessages::class, Pages\ClientStoreListing::class]);
        $unread = $page instanceof Pages\EditTenant || $page instanceof Pages\ClientMessages || $page instanceof Pages\ClientStoreListing
            ? Pages\ClientMessages::unreadFor($page->getRecord())
            : 0;

        return array_map(fn ($item) => $item->getLabel() === 'Messages' && $unread > 0 ? $item->badge((string) $unread, 'warning') : $item, $items);
    }

    /** Card 10.6: clients with messages staff haven't read. */
    public static function getNavigationBadge(): ?string
    {
        if (! static::isStaff()) {
            return null;
        }

        $count = DB::table('client_messages as m')
            ->join('client_threads as t', 't.tenant_id', '=', 'm.tenant_id')
            ->where('m.from_staff', false)
            ->whereColumn('m.id', '>', 't.staff_read_up_to')
            ->distinct()
            ->count('m.tenant_id');

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Clients with unread messages';
    }

    /**
     * No two active clients on one shop domain. Saving a suspended client is not blocked, so staff
     * can always untangle a duplicate.
     */
    public static function uniqueActiveShopDomain(Get $get, ?Tenant $record): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($get, $record): void {
            $domain = ShopifyConnectFlow::canonicalDomain((string) $value);
            $status = $get('status') ?? $record?->status ?? 'active';

            if ($domain === '' || $status !== 'active') {
                return;
            }

            $taken = Tenant::whereRaw('lower(shopify_shop_domain) = ?', [$domain])
                ->where('status', 'active')
                ->when($record, fn (Builder $query) => $query->whereKeyNot($record->getKey()))
                ->exists();

            if ($taken) {
                $fail('Another active client already uses this Shopify shop domain.');
            }
        };
    }

    /**
     * Reads the store's languages and turns on every supported one, saved right away.
     */
    public static function languagesFromStore(Tenant $record, Set $set): void
    {
        try {
            $changed = app(ClientLanguages::class)->refresh($record, allowAll: true);
        } catch (CommerceException) {
            Notification::make()->danger()->title('The store can\'t be reached. Try again in a minute.')->send();

            return;
        }

        if (! $changed) {
            Notification::make()->warning()->title('The store offers none of the languages the app supports')->send();

            return;
        }

        $set('languages', ClientLanguages::codesOf($record));
        $set('default_language', $record->defaultLanguage());

        Notification::make()->success()->title('Languages saved from the store')->send();
    }

    /** Who may do what with a client lives in TenantPolicy (also used by bulk actions). */
    public static function isStaff(): bool
    {
        return (bool) auth()->user()?->hasRole('super_admin');
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        // Resource-level access: super_admin + owner + admin can hit Client pages.
        return $user->hasAnyRole(['super_admin', 'owner', 'admin']);
    }

    public static function shouldRegisterNavigation(): bool
    {
        $user = auth()->user();

        if (! $user) {
            return false;
        }

        return $user->hasRole('super_admin');
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();

        $user = auth()->user();

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if ($user->hasRole('super_admin')) {
            return $query;
        }

        if ($user->hasAnyRole(['owner', 'admin']) && $user->tenant_id !== null) {
            return $query->where('id', $user->tenant_id);
        }

        return $query->whereRaw('1 = 0');
    }
}
