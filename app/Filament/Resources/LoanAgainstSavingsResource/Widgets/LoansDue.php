<?php

namespace App\Filament\Resources\LoanAgainstSavingsResource\Widgets;

use App\Filament\Concerns\LoadsOnPageLoad;
use App\Models\LoanAgainstSavings;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;

class LoansDue extends BaseWidget
{
    use LoadsOnPageLoad;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->query(
                LoanAgainstSavings::query()->orderBy('is_paid')->orderBy('paid_on')
            )
            ->columns([
                TextColumn::make('reason'),
                TextColumn::make('balance')
                    ->money('USD')
                    ->sortable(),
                TextColumn::make('paid_on')
                    ->date()
                    ->sortable(),
                ToggleColumn::make('is_paid')->afterStateUpdated(fn () => $this->dispatch('payment-updated')),
            ])
            ->paginated(false);
    }
}
