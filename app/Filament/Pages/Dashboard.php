<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\BenefitTrackingMode;
use App\Filament\Resources\CardResource\Widgets\SpentPayingSaving;
use App\Filament\Resources\LoanAgainstSavingsResource\Widgets\LoansDue;
use App\Filament\Widgets\AccountWidget;
use App\Filament\Widgets\BenefitUsageChart;
use App\Filament\Widgets\CardWidget;
use App\Filament\Widgets\PastStatsChart;
use App\Filament\Widgets\PendingReviewTransactions;
use App\Filament\Widgets\PointsByProgram;
use App\Filament\Widgets\RedemptionValueChart;
use App\Filament\Widgets\SpendsThisMonth;
use App\Filament\Widgets\UncategorizedTransactions;
use App\Filament\Widgets\UtilityLinks;
use App\Models\Activity;
use App\Models\Contact;
use App\Models\Payment;
use App\Models\SimpleFin\SimpleFinAccount;
use App\Models\SimpleFin\SimpleFinTransaction;
use App\Services\Dashboard\DumpChartData;
use App\Services\TravelWallet\UnusedBenefitFeed;
use Filament\Pages\Dashboard as BaseDashboard;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

class Dashboard extends BaseDashboard
{
    protected static ?string $navigationLabel = 'Today';

    protected string $view = 'filament.pages.dashboard';

    public const SECTIONS = [
        'today' => 'Today',
        'flow' => 'Cash flow',
        'travel' => 'Travel wallet',
        'review' => 'Inbox',
        'balances' => 'Balances',
        'history' => 'History',
    ];

    #[Url(as: 'view')]
    public string $section = 'today';

    public function getTitle(): string
    {
        return self::SECTIONS[$this->section] ?? self::SECTIONS['today'];
    }

    public function getWidgets(): array
    {
        return match ($this->section) {
            'flow' => [SpendsThisMonth::class, LoansDue::class],
            'balances' => [CardWidget::class, AccountWidget::class],
            'travel' => [PointsByProgram::class, BenefitUsageChart::class, RedemptionValueChart::class],
            'history' => [PastStatsChart::class],
            'review' => [PendingReviewTransactions::class, UncategorizedTransactions::class],
            default => [UtilityLinks::class],
        };
    }

    #[On('payment-updated')]
    #[On('inbox-updated')]
    public function refreshSummary(): void
    {
        // Re-render this page's totals when a child table changes.
    }

    protected function getViewData(): array
    {
        $section = array_key_exists($this->section, self::SECTIONS) ? $this->section : 'today';
        $data = ['active' => $section, 'sections' => self::SECTIONS];
        if (in_array($section, ['today', 'flow'], true)) {
            $data['forecast'] = SpentPayingSaving::getMoneyData(currentOnly: $section === 'today');
            $data['month'] = $data['forecast'][now()->format('M')];
            $data['oldestBalance'] = SimpleFinAccount::query()->where('use_balance', true)->whereNotNull('balance_date')->oldest('balance_date')->first()?->balance_date;
        }

        if (in_array($section, ['today', 'travel'], true)) {
            $data['credits'] = app(UnusedBenefitFeed::class)->dueQuery()
                ->where('tracking_mode', BenefitTrackingMode::Track)
                ->whereDate('next_refresh_at', '<=', today()->addDays($section === 'today' ? 14 : 90))
                ->get();
        }

        if ($section === 'today') {
            $data['due'] = Payment::query()->forPaymentCheck()->where('is_paid', false)
                ->with('spend')->get()
                ->filter(fn (Payment $payment): bool => ! $payment->isConfirmed() && $payment->scheduledDate()->lte(today()))
                ->sortBy(fn (Payment $payment) => $payment->scheduledDate())->values();
            $data['suggestions'] = SimpleFinTransaction::query()->postedActivity()->whereNotNull('spend_id')->where('is_confirmed', false)->count();
            $data['unassigned'] = SimpleFinTransaction::query()->postedActivity()->whereNull('spend_id')->count();
            $data['unread'] = Contact::query()->where('status', 'unread')->count();
        }

        if ($section === 'review') {
            $data['inquiries'] = Contact::query()->where('status', 'unread')->latest()->limit(4)->get();
        }

        if ($section === 'travel') {
            $data['activities'] = Activity::query()->whereDate('end_date', '>=', today())->oldest('start_date')->limit(6)->get();
        }

        if (in_array($section, ['history', 'balances'], true)) {
            $data['stats'] = DumpChartData::currentStats();
        }

        return $data;
    }
}
