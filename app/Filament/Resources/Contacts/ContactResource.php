<?php

namespace App\Filament\Resources\Contacts;

use App\Filament\Resources\Contacts\Pages\ManageContacts;
use App\Models\Contact;
use BackedEnum;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ContactResource extends Resource
{
    protected static string|\UnitEnum|null $navigationGroup = 'Inbox';

    private const STATUSES = [
        'unread' => 'Unread',
        'reviewed' => 'Reviewed',
        'replied' => 'Replied',
        'archived' => 'Archived',
    ];

    protected static ?string $model = Contact::class;

    protected static ?string $navigationLabel = 'Contact requests';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelope;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextInput::make('contact')
                    ->label('Email or phone')
                    ->disabled(),
                TextInput::make('name')
                    ->disabled(),
                Textarea::make('message')
                    ->disabled(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                TextEntry::make('name'),
                TextEntry::make('contact')->label('Email or phone')->copyable(),
                TextEntry::make('message')->columnSpanFull(),
                TextEntry::make('created_at')->dateTime(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                SelectColumn::make('status')
                    ->options(self::STATUSES)
                    ->rules(['required', 'in:'.implode(',', array_keys(self::STATUSES))]),
                TextColumn::make('name')->searchable(),
                TextColumn::make('contact')->label('Email / phone')->searchable(),
                TextColumn::make('ab_message')->label('Message')->wrap(),
                TextColumn::make('created_at')->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(self::STATUSES),
            ])
            ->recordActions([
                ViewAction::make(),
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
        return [
            'index' => ManageContacts::route('/'),
        ];
    }
}
