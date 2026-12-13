<?php

namespace App\Filament\Resources;

use App\Filament\Navigation\NavigationGroups;
use App\Filament\Resources\UserResource\Pages;
use App\Models\Tenant;
use App\Models\User;
use BackedEnum;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Components\Select as SelectComponent;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class UserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-users';

    /** Staff manage every user under System; a client manages their own team under Settings. */
    public static function getNavigationGroup(): string|\UnitEnum|null
    {
        return NavigationGroups::isStaff() ? NavigationGroups::SYSTEM : NavigationGroups::SETTINGS;
    }

    public static function getNavigationSort(): ?int
    {
        return NavigationGroups::isStaff() ? 1 : 7;
    }

    /** Clients see their people as "Team"; staff keep "Users" since they see everyone's. */
    public static function getModelLabel(): string
    {
        return NavigationGroups::isStaff() ? 'user' : 'team member';
    }

    public static function getPluralModelLabel(): string
    {
        return NavigationGroups::isStaff() ? 'users' : 'team';
    }

    public static function getNavigationLabel(): string
    {
        return NavigationGroups::isStaff() ? 'Users' : 'Team';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->schema([
            Forms\Components\TextInput::make('name')
                ->required()
                ->maxLength(255),

            Forms\Components\TextInput::make('email')
                ->email()
                ->required()
                ->maxLength(255)
                ->unique(ignoreRecord: true),

            Forms\Components\TextInput::make('password')
                ->password()
                ->revealable()
                ->required(fn (?User $record) => $record === null)
                ->dehydrated(fn ($state) => filled($state)),

            SelectComponent::make('tenant_id')
                ->label('Client')
                ->options(fn () => Tenant::query()->pluck('name', 'id'))
                ->searchable()
                ->nullable()
                ->visible(fn () => auth()->user()?->hasRole('super_admin')),

            SelectComponent::make('roles')
                ->label('Roles')
                ->multiple()
                ->options(fn () => self::getAssignableRolesForForm())
                ->required()
                ->dehydrated(false)
                ->afterStateHydrated(function (SelectComponent $component, ?User $record): void {
                    if ($record) {
                        $component->state($record->roles->pluck('name')->toArray());
                    }
                }),
        ]);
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

                Tables\Columns\TextColumn::make('email')
                    ->sortable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('tenant.name')
                    ->label('Client')
                    ->sortable()
                    ->searchable(),

                Tables\Columns\TextColumn::make('roles.name')
                    ->label('Roles')
                    ->badge(),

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
                    // UserPolicy::deleteAny also guards this; staff only, like single delete.
                    Actions\DeleteBulkAction::make()
                        ->authorize(fn (): bool => (bool) auth()->user()?->hasRole('super_admin')),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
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

        // An owner without a client would otherwise match tenant_id IS NULL, i.e. staff accounts.
        if ($user->hasRole('owner') && $user->tenant_id !== null) {
            return $query->where('tenant_id', $user->tenant_id);
        }

        return $query->whereRaw('1 = 0');
    }

    protected static function getAssignableRolesForForm(): array
    {
        $user = auth()->user();

        if (! $user) {
            return [];
        }

        if ($user->hasRole('super_admin')) {
            $roles = ['super_admin', 'owner', 'admin', 'editor'];
        } elseif ($user->hasRole('owner')) {
            $roles = ['admin', 'editor'];
        } else {
            $roles = [];
        }

        return collect($roles)
            ->mapWithKeys(function (string $role): array {
                return [$role => Str::headline($role)];
            })
            ->all();
    }
}
