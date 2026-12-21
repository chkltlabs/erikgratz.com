<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\LoadsOnPageLoad;
use App\Filament\Forms\Fields\SpendAssociationField;
use App\Models\SimpleFin\SimpleFinTransaction;
use App\Models\SimpleFinRule;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;

class PendingReviewTransactions extends BaseWidget
{
    use LoadsOnPageLoad;

    protected int|string|array $columnSpan = 'full';

    #[Locked]
    public ?string $lastConfirmed = null;

    protected static ?string $heading = 'Suggested matches';

    #[On('inbox-updated')]
    public function refreshInbox(): void
    {
        $this->resetPage();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                SimpleFinTransaction::query()->postedActivity()
                    ->whereNotNull('spend_id')
                    ->where('is_confirmed', false)
            )
            ->defaultSort('posted', 'desc')
            ->headerActions([
                Action::make('undoConfirm')
                    ->label('Undo last confirmation')
                    ->visible(fn (): bool => $this->lastConfirmed !== null)
                    ->action(function (): void {
                        SimpleFinTransaction::query()->postedActivity()->whereKey($this->lastConfirmed)
                            ->where('is_confirmed', true)->whereNotNull('spend_id')
                            ->update(['is_confirmed' => false]);
                        $this->lastConfirmed = null;
                        $this->dispatch('inbox-updated');
                    }),
            ])
            ->emptyStateHeading('No matches waiting for review')
            ->columns([
                Tables\Columns\Layout\Split::make([
                    Tables\Columns\Layout\Stack::make([
                        Tables\Columns\TextColumn::make('payee')
                            ->weight('semibold')->wrap(),
                        Tables\Columns\TextColumn::make('description')
                            ->color('gray')->wrap(),
                    ]),
                    Tables\Columns\TextColumn::make('amount')
                        ->money('USD')
                        ->description(fn (SimpleFinTransaction $record): ?string => $record->posted?->format('M j, Y')),
                    Tables\Columns\TextColumn::make('spend.display_name')
                        ->prefix('Suggested · ')->wrap()->color('primary'),
                ])->from('md'),
            ])
            ->recordActions([
                Action::make('confirm')
                    ->label('Confirm')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->action(function (SimpleFinTransaction $record): void {
                        $record->update(['is_confirmed' => true]);
                        $this->lastConfirmed = $record->getKey();
                        $this->dispatch('inbox-updated');
                    }),
                Action::make('assign')
                    ->label('Re-assign')
                    ->icon('heroicon-o-pencil')
                    ->databaseTransaction()
                    ->after(fn () => $this->dispatch('inbox-updated'))
                    ->schema([
                        SpendAssociationField::make('spend', true),
                        Forms\Components\Toggle::make('create_rule')
                            ->label('Save as rule for future transactions')
                            ->live(),
                        Forms\Components\TextInput::make('rule_pattern')
                            ->label('Matching Pattern')
                            ->placeholder('e.g. Netflix')
                            ->required(fn (Get $get) => $get('create_rule'))
                            ->visible(fn (Get $get) => $get('create_rule')),
                    ])
                    ->fillForm(fn (SimpleFinTransaction $record): array => [
                        'spend_type' => $record->spend_type,
                        'spend_id' => $record->spend_id,
                        'rule_pattern' => $record->payee ?: $record->description,
                    ])
                    ->action(function (SimpleFinTransaction $record, array $data) {
                        $record->update([
                            'spend_type' => $data['spend_type'],
                            'spend_id' => $data['spend_id'],
                            'is_confirmed' => true,
                        ]);

                        if ($data['create_rule'] ?? false) {
                            SimpleFinRule::create([
                                'pattern' => $data['rule_pattern'],
                                'spend_type' => $data['spend_type'],
                                'spend_id' => $data['spend_id'],
                            ]);

                            Notification::make()
                                ->title('Rule created')
                                ->success()
                                ->send();
                        }
                    }),
                Action::make('reject')
                    ->label('Reject')
                    ->after(fn () => $this->dispatch('inbox-updated'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->action(fn (SimpleFinTransaction $record) => $record->update([
                        'spend_type' => null,
                        'spend_id' => null,
                    ])),
            ])
            ->bulkActions([
                BulkAction::make('confirm_selected')
                    ->label('Confirm Selected')
                    ->requiresConfirmation()
                    ->after(fn () => $this->dispatch('inbox-updated'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->action(fn (Collection $records) => $records->each->update(['is_confirmed' => true])),
            ]);
    }
}
