<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\LoadsOnPageLoad;
use App\Filament\Forms\Fields\SpendAssociationField;
use App\Models\Banking\BankTransaction;
use App\Models\TransactionRule;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Livewire\Attributes\On;

class UncategorizedTransactions extends BaseWidget
{
    use LoadsOnPageLoad;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Uncategorized transactions';

    #[On('inbox-updated')]
    public function refreshInbox(): void
    {
        $this->resetPage();
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(
                BankTransaction::query()->postedActivity()
                    ->whereNull('spend_id')
                    ->orderByDesc('posted')
            )
            ->emptyStateHeading('All transactions categorized')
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
                        ->description(fn (BankTransaction $record): ?string => $record->posted?->format('M j, Y')),
                ])->from('md'),
            ])
            ->recordActions([
                Action::make('assign')
                    ->label('Assign')
                    ->icon('heroicon-o-link')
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
                    ->fillForm(fn (BankTransaction $record): array => [
                        'rule_pattern' => $record->payee ?: $record->description,
                    ])
                    ->action(function (BankTransaction $record, array $data) {
                        $record->update([
                            'spend_type' => $data['spend_type'],
                            'spend_id' => $data['spend_id'],
                            'is_confirmed' => true,
                        ]);

                        if ($data['create_rule'] ?? false) {
                            TransactionRule::create([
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
            ]);
    }
}
