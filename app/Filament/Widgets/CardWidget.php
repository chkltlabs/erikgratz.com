<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\HasMathInputColumn;
use App\Filament\Concerns\LoadsOnPageLoad;
use App\Models\Card;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

class CardWidget extends BaseWidget
{
    use HasMathInputColumn;
    use LoadsOnPageLoad;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Cards';

    public function table(Table $table): Table
    {
        return $table
            ->query(Card::query()->orderByRaw('CASE WHEN due_date < ? THEN 1 ELSE 0 END', [today()->day])->orderBy('due_date'))
            ->paginated(false)
            ->columns([
                TextColumn::make('name')
                    ->description(function (Model $record): string {
                        $month = $record->due_date < today()->day ? today()->addMonthNoOverflow() : today();
                        $date = $month->day(min($record->due_date, $month->daysInMonth));

                        return 'Due '.($date->isToday() ? 'today' : $date->format('M j')).' · Updated '.$record->updated_at->shortRelativeDiffForHumans();
                    })
                    ->color(fn (Model $record): ?string => min($record->due_date, today()->daysInMonth) === today()->day ? 'warning' : null),

                $this->mathInputColumn('balance')
                    ->summarize(Sum::make()->money()->label('')),
                $this->mathInputColumn('pending')
                    ->summarize(Sum::make()->money()->label('')),
                $this->mathInputColumn('interest_saving_balance')
                    ->label('ISB')
                    ->summarize([
                        Sum::make()->money()->label('Total'),
                        Sum::make()
                            ->query(fn (Builder $query) => $query->where('due_date', '>=', now()->day))
                            ->money()->label('Unpaid'),
                    ]),
                $this->mathInputColumn('interest_free_balance')
                    ->label('0% Bal')
                    ->summarize(Sum::make()->money()->label('')),
                $this->mathInputColumn('points_balance', asInteger: true)
                    ->label('Pts Bal')
                    ->summarize(Sum::make()->numeric()->label('')),
            ]);
    }
}
