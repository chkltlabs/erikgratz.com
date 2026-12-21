<?php

namespace App\Filament\Resources;

use App\Enums\CardProduct;
use App\Enums\PointsProgram;
use App\Filament\Resources\CardResource\Pages;
use App\Filament\Resources\CardResource\Pages\CreateCard;
use App\Filament\Resources\CardResource\Pages\EditCard;
use App\Filament\Resources\CardResource\Pages\ListCards;
use App\Filament\Resources\CardResource\RelationManagers\BenefitsRelationManager;
use App\Filament\Resources\CardResource\RelationManagers\BookingPerksRelationManager;
use App\Filament\Resources\CardResource\RelationManagers\EarningRatesRelationManager;
use App\Filament\Resources\CardResource\RelationManagers\PaymentsRelationManager;
use App\Models\Card;
use App\Models\SimpleFin\SimpleFinAccount;
use App\Models\User;
use App\Services\TravelWallet\CardProductCatalog;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class CardResource extends Resource
{
    protected static string|\UnitEnum|null $navigationGroup = 'Money';

    protected static ?string $model = Card::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-credit-card';

    protected static ?string $navigationLabel = 'Cards';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Fieldset::make('Basic Info')
                    ->columns(3)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(191)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (?string $state, Set $set, Get $get): void {
                                if (filled($get('benefit_set'))) {
                                    return;
                                }

                                $product = CardProduct::fromCardName((string) $state);
                                if ($product !== null) {
                                    $set('benefit_set', $product->value);
                                }
                            }),
                        Select::make('user_id')
                            ->label('Cardholder')
                            ->options(
                                User::all()
                                    ->pluck('name', 'id')
                            ),
                        ColorPicker::make('color'),
                    ])->columnSpanFull(),
                Select::make('benefit_set')
                    ->label('Benefit set')
                    ->helperText('Copies this product\'s unused official credits, earning rates, and perks onto the new card.')
                    ->options(fn (): array => app(CardProductCatalog::class)->options())
                    ->searchable()
                    ->nullable()
                    ->dehydrated(false)
                    ->hiddenOn('edit')
                    ->columnSpanFull(),
                Fieldset::make('Important Numbers')
                    ->columns(5)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('limit')
                            ->required()
                            ->prefix('$')
                            ->numeric()
                            ->default(0),
                        DatePicker::make('date_opened')
                            ->required(),
                        Select::make('due_date')
                            ->label('Due on')
                            ->options(
                                array_combine(
                                    range(1, 31),
                                    array_map(
                                        fn ($num) => now()->day($num)->format('jS'),
                                        range(1, 31)
                                    )
                                )
                            )
                            ->required(),
                        Select::make('statement_date')
                            ->label('Statement closes on')
                            ->options(
                                array_combine(
                                    range(1, 31),
                                    array_map(
                                        fn ($num) => now()->day($num)->format('jS'),
                                        range(1, 31)
                                    )
                                )
                            )
                            ->required(),
                        TextInput::make('annual_fee')
                            ->required()
                            ->prefix('$')
                            ->numeric()
                            ->default(0),
                    ]),
                Fieldset::make('Balance and Interest')
                    ->columns(5)
                    ->columnSpanFull()
                    ->schema([
                        TextInput::make('balance')
                            ->required()
                            ->prefix('$')
                            ->numeric()
                            ->default(0),
                        TextInput::make('pending')
                            ->required()
                            ->prefix('$')
                            ->numeric()
                            ->default(0),
                        TextInput::make('interest_saving_balance')
                            ->required()
                            ->prefix('$')
                            ->numeric()
                            ->default(0),
                        TextInput::make('interest_free_balance')
                            ->required()
                            ->prefix('$')
                            ->numeric()
                            ->default(0),
                        TextInput::make('interest_free_balance_payment')
                            ->required()
                            ->prefix('$')
                            ->numeric()
                            ->default(0),
                    ]),
                Fieldset::make('Points and Bonus')
                    ->columnSpanFull()
                    ->columns(5)
                    ->schema([
                        TextInput::make('points_balance')
                            ->required()
                            ->numeric()
                            ->default(0),
                        TextInput::make('points_bonus')
                            ->required()
                            ->numeric()
                            ->default(0),
                        TextInput::make('points_bonus_spend')
                            ->required()
                            ->numeric()
                            ->default(0),
                        TextInput::make('points_bonus_period'),
                        Select::make('points_program')
                            ->options(PointsProgram::asSelectArray()),
                    ]),
                Select::make('simple_fin_account_id')
                    ->label('Historical bank account')
                    ->options(function (?Card $record = null) {
                        $query = SimpleFinAccount::query()->whereNull('source');
                        if ($record && $record->user_id) {
                            $query->where('user_id', $record->user_id);
                        }

                        return $query->pluck('name', 'id');
                    })
                    ->searchable()
                    ->dehydrated(false)
                    ->formatStateUsing(fn (?Card $record = null): ?string => $record?->simpleFinAccount()->whereNull('source')->value('id'))
                    ->visible(fn (?Card $record = null): bool => $record && SimpleFinAccount::whereNull('source')->where('user_id', $record->user_id)->exists())
                    ->afterStateUpdated(function ($state, Card $record) {
                        // Unset previous association
                        SimpleFinAccount::whereNull('source')->where('associated_type', 'card')
                            ->where('associated_id', $record->id)
                            ->update([
                                'associated_id' => null,
                                'associated_type' => null,
                            ]);

                        if ($state) {
                            SimpleFinAccount::whereNull('source')->where('user_id', $record->user_id)->where('id', $state)->update([
                                'associated_id' => $record->id,
                                'associated_type' => 'card',
                            ]);
                        }
                    })
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('user.name')
                    ->sortable(),
                TextColumn::make('limit')
                    ->money()
                    ->summarize(Sum::make()->money()->label(''))
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->sortable(),
                TextColumn::make('balance')
                    ->money()
                    ->summarize(Sum::make()->money()->label(''))
                    ->sortable(),
                TextColumn::make('pending')
                    ->money()
                    ->summarize(Sum::make()->money()->label(''))
                    ->sortable(),
                TextColumn::make('interest_saving_balance')
                    ->label('ISB')
                    ->money()
                    ->summarize(Sum::make()->money()->label(''))
                    ->sortable(),
                TextColumn::make('interest_free_balance')
                    ->label('0% Bal')
                    ->money()
                    ->summarize(Sum::make()->money()->label(''))
                    ->sortable(),
                TextColumn::make('due_date')
                    ->label('Due')
                    ->formatStateUsing(fn ($state): string => now()->day($state)->format('jS'))
                    ->sortable(),
                TextColumn::make('plannedPaymentTotal')
                    ->money()
                    ->sortable(),
                IconColumn::make('has_satisfied_sub')->boolean(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('balance', 'desc')
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        //        return [
        //            'index' => Pages\ManageCards::route('/'),
        //        ];
        return [
            'index' => ListCards::route('/'),
            'create' => CreateCard::route('/create'),
            'edit' => EditCard::route('/{record}/edit'),
        ];
    }

    public static function getRelations(): array
    {
        return [
            BenefitsRelationManager::class,
            EarningRatesRelationManager::class,
            BookingPerksRelationManager::class,
            PaymentsRelationManager::class,
        ];
    }
}
