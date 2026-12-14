<?php

namespace App\Filament\Resources\Packages\Schemas;

use Filament\Forms;
use Filament\Schemas\Schema;

class PackageForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Forms\Components\TextInput::make('name')
                    ->required()
                    ->maxLength(255),

                Forms\Components\TextInput::make('slug')
                    ->label('Link name')
                    ->helperText('Used in sign-up links, e.g. /subscriptions?plan=growth. Filled in from the name when left empty.')
                    ->alphaDash()
                    ->maxLength(255)
                    ->unique(ignoreRecord: true)
                    ->dehydrateStateUsing(fn (?string $state) => filled($state) ? strtolower($state) : null)
                    ->required(fn (string $operation) => $operation === 'edit'),

                Forms\Components\Textarea::make('description')
                    ->rows(3)
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('price')
                    ->required()
                    ->numeric()
                    ->prefix('$')
                    ->minValue(0),

                Forms\Components\Repeater::make('features')
                    ->label('Features')
                    ->helperText('One line each, in the order shown on the sign-up page.')
                    ->simple(Forms\Components\TextInput::make('feature')->required()->maxLength(255))
                    ->reorderable()
                    ->defaultItems(0)
                    ->addActionLabel('Add a feature')
                    ->columnSpanFull(),

                Forms\Components\Toggle::make('is_active')
                    ->label('Active')
                    ->default(true),

                Forms\Components\Toggle::make('is_popular')
                    ->label('Most popular')
                    ->helperText('Shows a "Most popular" badge on this plan on the sign-up page.')
                    ->default(false),

                Forms\Components\TextInput::make('sort_order')
                    ->numeric()
                    ->default(0)
                    ->minValue(0),
            ]);
    }
}
