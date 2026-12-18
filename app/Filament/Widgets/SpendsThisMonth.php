<?php

namespace App\Filament\Widgets;

use App\Enums\CurrencyCode;
use App\Filament\Concerns\LoadsOnPageLoad;
use App\Models\Payment;
use Filament\Actions\Action;
use Filament\Tables\Columns\Layout\Split;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\Locked;

class SpendsThisMonth extends BaseWidget
{
    use LoadsOnPageLoad;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Payment check';

    #[Locked]
    public ?int $lastUsdPayment = null;

    public function table(Table $table): Table
    {
        return $table
            ->query(Payment::query()->forPaymentCheck()->with(['spend', 'card'])
                ->orderBy('is_paid')->orderByRaw('DAY(paid_on)'))
            ->description(function (): HtmlString {
                $unpaid = Payment::query()->forPaymentCheck()->with('spend')->get()
                    ->reject(fn (Payment $payment): bool => $payment->isConfirmed() || $payment->spend?->is_income)
                    ->sum(fn (Payment $payment): float => $payment->amountInUsd());

                return new HtmlString('Unpaid expenses <b data-money>$'.number_format($unpaid, 2).'</b> · This month and overdue one-time payments. Confirm recurring expenses one cycle at a time.');
            })
            ->emptyStateHeading('No payments to check')
            ->columns([
                Split::make([
                    TextColumn::make('spend.name')->weight('semibold')->wrap()
                        ->description(fn (Payment $record): ?string => $record->card?->name),
                    TextColumn::make('amount')
                        ->state(fn (Payment $record): float => $record->amountInUsd())
                        ->money('USD'),
                    TextColumn::make('paid_on')->label('Scheduled')
                        ->state(fn (Payment $record) => $record->scheduledDate())->date('M j, Y'),
                    TextColumn::make('is_paid')->label('Status')
                        ->state(fn (Payment $record): string => $record->paymentStatus())
                        ->badge()
                        ->color(fn (string $state): string => match ($state) {
                            'Confirmed' => 'success',
                            'Past due · Unconfirmed' => 'danger',
                            'Due today' => 'warning',
                            default => 'gray',
                        }),
                ])->from('md'),
            ])
            ->headerActions([
                Action::make('undoPayment')
                    ->label('Undo last payment')
                    ->visible(fn (): bool => $this->lastUsdPayment !== null)
                    ->action(function (): void {
                        Payment::query()->whereKey($this->lastUsdPayment)
                            ->where('is_paid', true)->where('currency', CurrencyCode::USD)
                            ->first()?->update(['is_paid' => false]);
                        $this->lastUsdPayment = null;
                        $this->dispatch('payment-updated');
                    }),
            ])
            ->recordActions([
                Action::make('confirmPayment')
                    ->label('Mark paid')
                    ->visible(fn (Payment $record): bool => ! $record->isConfirmed())
                    ->requiresConfirmation()
                    ->modalDescription('Confirm that the payment took place. Foreign one-time payments settle to USD using the scheduled date.')
                    ->databaseTransaction()
                    ->action(function (Payment $record): void {
                        $wasUsd = $record->currency->isUsd();
                        $record->confirmPayment();
                        // A foreign settlement changes both amount and currency.
                        $this->lastUsdPayment = $wasUsd && $record->is_paid ? $record->getKey() : null;
                    })
                    ->after(fn () => $this->dispatch('payment-updated')),
                Action::make('undo')
                    ->label('Undo')
                    ->visible(fn (Payment $record): bool => $record->isConfirmed() && ! $record->is_paid)
                    ->action(function (Payment $record): void {
                        $record->confirmed_cycle = null;
                        $record->save();
                        $this->dispatch('payment-updated');
                    }),
            ]);
    }
}
