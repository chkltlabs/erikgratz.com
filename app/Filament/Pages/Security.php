<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Models\SecurityDailyMetric;
use App\Models\SecurityEvent;
use App\Services\Security\PrivateArtifact;
use App\Services\Security\SecurityMonitor;
use Chkltlabs\Decoy\Decoy;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use UnitEnum;

class Security extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Laravel Decoy';

    protected static ?string $title = 'Security';

    protected string $view = 'filament.pages.security';

    public static function canAccess(): bool
    {
        return Gate::allows('viewSecurity');
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('verify')->label('Verify marker detection')->action(function (): void {
            Gate::authorize('viewSecurity');
            $ok = Decoy::verify();
            Notification::make()->title($ok ? 'Marker check passed' : 'Marker check failed')->status($ok ? 'success' : 'danger')->send();
        })];
    }

    public function table(Table $table): Table
    {
        $filters = [];
        foreach (['severity', 'surface', 'detector', 'notification', 'status', 'phase', 'action'] as $column) {
            $filters[] = SelectFilter::make($column)->options(fn (): array => SecurityEvent::query()->distinct()->pluck($column, $column)->all());
        }

        $filters[] = Filter::make('day')->schema([DatePicker::make('day')->label('Detected on')])->query(fn (Builder $query, array $data): Builder => $query->when($data['day'] ?? null, fn (Builder $builder, string $day): Builder => $builder->whereDate('created_at', $day)));

        return $table->query(SecurityEvent::query())->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('created_at')->label('Detected')->dateTime()->sortable(),
                TextColumn::make('detector')->description(fn (SecurityEvent $record): string => $record->surface.($record->synthetic ? ' · Test' : ''))->searchable(),
                TextColumn::make('severity')->badge()->color(fn (string $state): string => match ($state) {
                    'high' => 'danger','medium' => 'warning',default => 'gray'
                }),
                TextColumn::make('action')->description(fn (SecurityEvent $record): ?string => $record->outcome),
                TextColumn::make('notification')->label('Slack'),
                TextColumn::make('status')->badge(),
                TextColumn::make('id')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('subject')->label('Session')->limit(12)->searchable()->copyable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('restricted_until')->dateTime()->toggleable(isToggledHiddenByDefault: true),
            ])->filters($filters)->recordActions([
                Action::make('review')->schema([
                    Select::make('status')->required()->options(['confirmed' => 'Confirmed', 'benign' => 'Benign', 'inconclusive' => 'Inconclusive'])->in(['confirmed', 'benign', 'inconclusive']),
                ])->modalDescription(fn (SecurityEvent $record): string => "{$record->id} · {$record->category} · {$record->phase} · marker ".($record->version ?? '—'))->action(function (SecurityEvent $record, array $data): void {
                    Gate::authorize('viewSecurity');
                    $record->update(['status' => $data['status'], 'reviewed_at' => now(), 'reviewer' => auth()->id()]);
                }),
                Action::make('release')->visible(fn (SecurityEvent $record): bool => $record->subject !== null && $record->restricted_until?->isFuture())->requiresConfirmation()->action(function (SecurityEvent $record): void {
                    Gate::authorize('viewSecurity');
                    Decoy::release($record->subject);
                    SecurityEvent::where('subject', $record->subject)->where('restricted_until', '>', now())->update(['restricted_until' => now()]);
                }),
                Action::make('acknowledge')->visible(fn (SecurityEvent $record): bool => $record->notification === 'failed')->action(function (SecurityEvent $record): void {
                    Gate::authorize('viewSecurity');
                    $record->update(['notification' => 'acknowledged']);
                }),
            ]);
    }

    protected function getViewData(): array
    {
        Gate::authorize('viewSecurity');
        $events = SecurityEvent::query()->where('synthetic', false);
        $since = today()->subDays(13);
        $metrics = SecurityDailyMetric::where('day', '>=', $since)->orderByDesc('day')->get();
        $today = $metrics->where('day', today()->toDateString());
        $sent = $metrics->where('metric', 'sent')->sum('count');
        $reviewed = (clone $events)->whereIn('status', ['benign', 'confirmed'])->count();
        $benign = (clone $events)->where('status', 'benign')->count();
        $acted = $metrics->where('metric', 'acted')->sum('count');
        $lastCheck = SecurityDailyMetric::query()->where('detector', 'self-test')->whereIn('metric', ['verified', 'failed'])->latest('updated_at')->latest('id')->first();
        $summary = [
            'New signals' => (clone $events)->where('status', 'new')->count(),
            'Active restrictions' => (clone $events)->where('restricted_until', '>', now())->distinct()->count('subject'),
            'Reviewed as benign' => $reviewed ? round(100 * $benign / $reviewed, 1).'%' : '—',
            'Fit calls today' => ! SecurityMonitor::enabled('budget') ? 'Budget off' : $today->where('surface', 'fit')->where('metric', 'reserved')->sum('count').' / '.config('security.daily_limit'),
            'Tokens today' => $today->where('metric', 'tokens')->sum('count'),
            'Suppressed answers' => (clone $events)->where('outcome', 'suppressed')->count(),
            'Failed alerts' => (clone $events)->where('notification', 'failed')->count(),
            'Mean alert delay (14d)' => $sent ? round($metrics->where('metric', 'alert_ms')->sum('count') / $sent).' ms' : '—',
            'Mean response time (14d)' => $acted ? round($metrics->where('metric', 'response_ms')->sum('count') / $acted).' ms' : '—',
            'Pending alerts' => (clone $events)->where('notification', 'pending')->count(),
            'Last marker check' => $lastCheck ? ucfirst($lastCheck->metric).' · '.$lastCheck->day : 'Unverified',
            'Private identifier' => ! SecurityMonitor::enabled('artifact') ? 'Off' : (app(PrivateArtifact::class)->placed() ? 'Placed' : 'Missing'),
        ];

        return ['summary' => $summary, 'phase' => SecurityMonitor::enabled() ? SecurityMonitor::phase() : 'disabled',
            'enabled' => array_filter(['contact', 'fit', 'identity', 'artifact', 'public', 'notice', 'budget'], fn (string $name): bool => SecurityMonitor::enabled($name)),
            'days' => $metrics->groupBy('day'),
            'detectors' => $metrics->whereIn('metric', ['low', 'medium', 'high', 'verified', 'failed'])->groupBy('detector'),
            'phases' => SecurityDailyMetric::query()
                ->whereIn('surface', ['contact', 'fit'])
                ->where(fn (Builder $query) => $query->where('metric', 'traffic')->orWhere(fn (Builder $q) => $q->whereIn('detector', ['spatie', 'missing-fields', 'fit-marker'])->whereIn('metric', ['low', 'medium', 'high'])))
                ->selectRaw('phase,surface,metric,SUM(count) as total')
                ->groupBy('phase', 'surface', 'metric')->get()->groupBy(fn (SecurityDailyMetric $row): string => $row->surface.' · '.$row->phase),
        ];
    }
}
