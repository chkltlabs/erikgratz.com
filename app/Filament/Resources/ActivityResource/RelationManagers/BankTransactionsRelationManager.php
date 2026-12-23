<?php

namespace App\Filament\Resources\ActivityResource\RelationManagers;

use App\Models\Banking\BankTransaction;
use App\Services\Banking\ActivityTransactionReview;
use DomainException;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class BankTransactionsRelationManager extends RelationManager
{
    protected static string $relationship = 'bankTransactions';

    protected static ?string $title = 'Trip transactions';

    public function table(Table $table): Table
    {
        return $table
            ->relationship(null)
            ->query(fn (): Builder => app(ActivityTransactionReview::class)->visibleTransactions(auth()->user())->with('plaidTransaction'))
            ->recordTitleAttribute('description')
            ->description('Review posted purchases during the trip and nearby purchases that may have posted late.')
            ->defaultSort('bank_transactions.posted', 'desc')
            ->emptyStateHeading('No transactions to review')
            ->columns([
                TextColumn::make('purchase_date')
                    ->label('Date')
                    ->state(fn (BankTransaction $record) => $record->purchaseDate())
                    ->description(fn (BankTransaction $record): string => $record->plaidTransaction?->authorized_date || $record->transacted_at
                        ? 'Purchase date'
                        : 'Posting date')
                    ->date(),
                TextColumn::make('description')
                    ->label('Transaction')
                    ->description(fn (BankTransaction $record): ?string => $record->payee)
                    ->searchable(['description', 'payee']),
                TextColumn::make('account.name')->label('Account'),
                TextColumn::make('merchant_location')
                    ->label('Merchant location')
                    ->state(function (BankTransaction $record): string {
                        $location = $record->plaidTransaction?->payload?->location ?? null;

                        return collect([$location->city ?? null, $location->region ?? null, $location->country ?? null])
                            ->filter()->join(', ');
                    })
                    ->placeholder('—'),
                TextColumn::make('match_reason')
                    ->label('Matched by')
                    ->visible(fn (): bool => $this->reviewingSuggestions())
                    ->state(fn (BankTransaction $record): string => $record->purchaseDate()->gt($this->getOwnerRecord()->end_date->endOfDay())
                        ? 'Nearby merchant'
                        : 'Trip dates'),
                TextColumn::make('amount')->money('USD'),
            ])
            ->filters([
                SelectFilter::make('review')
                    ->label('Review status')
                    ->options(['possible' => 'Possible', 'approved' => 'Approved', 'denied' => 'Denied'])
                    ->default('possible')
                    ->selectablePlaceholder(false)
                    ->static()
                    ->baseQuery(fn (Builder $query, array $data): Builder => app(ActivityTransactionReview::class)
                        ->forReview($query, $this->getOwnerRecord(), $data['value'] ?? 'possible')),
            ], layout: FiltersLayout::AboveContent)
            ->recordActions([
                $this->decisionAction('approve', 'Approve', true)->color('success')
                    ->visible(fn (): bool => $this->reviewingSuggestions()),
                $this->decisionAction('deny', 'Deny', false)->color('gray')
                    ->visible(fn (): bool => $this->reviewingSuggestions()),
                $this->decisionAction('undo', 'Undo review', null)->color('gray')
                    ->visible(fn (): bool => ! $this->reviewingSuggestions()),
            ]);
    }

    private function reviewingSuggestions(): bool
    {
        return ($this->getTableFilterState('review')['value'] ?? 'possible') === 'possible';
    }

    private function decisionAction(string $name, string $label, ?bool $approved): Action
    {
        return Action::make($name)
            ->label($label)
            ->hidden(fn (): bool => $this->isReadOnly())
            ->action(function (BankTransaction $record, Action $action) use ($approved): void {
                try {
                    app(ActivityTransactionReview::class)->decide(auth()->user(), $this->getOwnerRecord(), $record, $approved);
                } catch (DomainException $error) {
                    $action->failureNotificationTitle($error->getMessage())->failure();
                }
            });
    }
}
