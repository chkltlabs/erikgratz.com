<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Http;

class UserResource extends Resource
{
    protected static string|\UnitEnum|null $navigationGroup = 'System';

    protected static ?string $model = User::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-users';

    protected static ?string $navigationLabel = 'Users';

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('email')
                    ->email()
                    ->required()
                    ->maxLength(191),
                TextInput::make('password')
                    ->password()
                    ->required(fn (string $context): bool => $context === 'create')
                    ->dehydrated(fn (?string $state): bool => filled($state))
                    ->maxLength(191),
                TextInput::make('name')
                    ->required()
                    ->maxLength(191),
                TextInput::make('imageUrl')
                    ->maxLength(191),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('email')
                    ->searchable(),
                TextColumn::make('imageUrl')
                    ->searchable(),

                TextColumn::make('is_admin')
                    ->label('Access')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Administrator' : 'No panel access')
                    ->color(fn (bool $state): string => $state ? 'primary' : 'gray'),
                TextColumn::make('connection')
                    ->label('SimpleFIN')
                    ->state(fn (User $record): string => filled($record->simple_fin_url) ? 'Connected' : 'Not connected')
                    ->badge()
                    ->color(fn (string $state): string => $state === 'Connected' ? 'success' : 'gray'),

                TextInputColumn::make('simple_fin_token')
                    ->label('SimpleFIN setup token')
                    ->type('password')
                    ->state(fn () => null)
                    ->updateStateUsing(fn () => null)
                    ->afterStateUpdated(function ($state, User $record) {
                        if (empty($state)) {
                            return;
                        }

                        $claimUrl = base64_decode($state, true);
                        if (! $claimUrl || ! filter_var($claimUrl, FILTER_VALIDATE_URL) || parse_url($claimUrl, PHP_URL_SCHEME) !== 'https') {
                            Notification::make()
                                ->title('Invalid Token')
                                ->danger()
                                ->send();

                            return;
                        }

                        try {
                            $response = Http::post($claimUrl);
                            if ($response->successful()) {
                                $record->update([
                                    'simple_fin_url' => $response->body(),
                                ]);

                                Notification::make()
                                    ->title('SimpleFIN URL updated successfully')
                                    ->success()
                                    ->send();
                            } else {
                                Notification::make()
                                    ->title('Failed to exchange token')
                                    ->body('Check your setup token and try again.')
                                    ->danger()
                                    ->send();
                            }
                        } catch (\Exception $e) {
                            Notification::make()
                                ->title('An error occurred')
                                ->body('Unable to connect to SimpleFIN. Try again later.')
                                ->danger()
                                ->send();
                        }
                    }),

                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->recordActions([
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [
            //
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListUsers::route('/'),
            'create' => CreateUser::route('/create'),
            'edit' => EditUser::route('/{record}/edit'),
        ];
    }
}
