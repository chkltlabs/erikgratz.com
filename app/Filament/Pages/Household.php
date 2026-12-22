<?php

namespace App\Filament\Pages;

use App\Models\Banking\BankFeedAccount;
use App\Models\User;
use App\Services\Banking\HouseholdBanking;
use App\Services\Banking\PlaidClient;
use App\Services\Banking\PlaidSync;
use App\Services\Banking\Reconciliation;
use BackedEnum;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Livewire\WithPagination;
use UnitEnum;

class Household extends Page
{
    use WithPagination;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-home';

    protected static string|UnitEnum|null $navigationGroup = 'Banking';

    protected string $view = 'filament.pages.household';

    public string $profile = '';

    public static function canAccess(): bool
    {
        return app(HouseholdBanking::class)->canManage(auth()->user());
    }

    public function updatedProfile(): void
    {
        $this->resetPage();
    }

    public function startLink(PlaidClient $client, int $profileId, ?int $connectionId = null): void
    {
        $this->attempt(function () use ($client, $profileId, $connectionId): void {
            $returnUrl = rtrim(config('app.url'), '/').static::getUrl(['plaid_return' => 1], isAbsolute: false);
            $this->redirect($client->beginHousehold($this->manager(), $profileId, $returnUrl, $connectionId));
        });
    }

    public function finishLink(PlaidClient $client, PlaidSync $sync, Reconciliation $reconciliation, bool $retryWhilePending = false): void
    {
        $this->attempt(function () use ($client, $sync, $reconciliation, $retryWhilePending): void {
            $manager = $this->manager();
            $connection = $client->finishHousehold($manager, $retryWhilePending);
            $run = $sync->run($connection);
            $reconciliation->acceptHouseholdMatches($manager);
            Notification::make()->title($run?->status === 'waiting'
                ? 'Connection verified. Plaid is preparing account history.'
                : 'Bank connection updated')->success()->send();
        });
    }

    public function cancelLink(): void
    {
        $this->manager();
        session()->forget(PlaidClient::HOUSEHOLD_LINK_SESSION);
        $this->resetErrorBag();
    }

    public function syncBank(HouseholdBanking $household, PlaidClient $client, PlaidSync $sync, Reconciliation $reconciliation, int $id): void
    {
        $this->attempt(function () use ($household, $client, $sync, $reconciliation, $id): void {
            $manager = $this->manager();
            $connection = $household->connections($manager)->where('environment', $client->environment())->findOrFail($id);
            $run = $sync->run($connection);
            $reconciliation->acceptHouseholdMatches($manager);
            Notification::make()->title($run?->status === 'waiting'
                ? 'Plaid is preparing account history.'
                : 'Bank activity updated')->success()->send();
        });
    }

    public function disconnect(HouseholdBanking $household, PlaidClient $client, int $id): void
    {
        $this->attempt(function () use ($household, $client, $id): void {
            $connection = $household->connections($this->manager())->where('environment', $client->environment())->findOrFail($id);
            $client->disconnect($connection);
            Notification::make()->title('Bank connection disconnected')->success()->send();
        });
    }

    public function pair(Reconciliation $reconciliation, string $debit, string $credit): void
    {
        $this->attempt(fn () => $reconciliation->pair($this->manager(), $debit, $credit, household: true));
    }

    public function acceptMatchedPayments(Reconciliation $reconciliation): void
    {
        $reconciliation->acceptHouseholdMatches($this->manager());
    }

    public function undoPair(Reconciliation $reconciliation, string $pair): void
    {
        $reconciliation->undo($this->manager(), $pair, household: true);
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $manager = $this->manager();
        $household = app(HouseholdBanking::class);
        $client = app(PlaidClient::class);
        $profiles = $household->profiles($manager);
        $selected = $profiles->find($this->profile);
        $feeds = $household->feeds($manager)->with('user')->orderBy('name')->get();
        $balances = $feeds->filter(fn (BankFeedAccount $feed): bool => $feed->balance !== null
            && ($feed->source === 'file' || $feed->available_for_sync));
        $cash = $balances->where('kind', 'account');
        $cards = $balances->where('kind', 'card');
        $transactions = $household->transactions($manager)->latest('posted')->orderBy('id');
        if ($selected) {
            $feeds = $feeds->where('user_id', $selected->id);
            $transactions->whereIn('bank_feed_account_id', $feeds->modelKeys());
        }

        return [
            'profiles' => $profiles,
            'configured' => $client->configured(),
            'pendingLink' => session()->has(PlaidClient::HOUSEHOLD_LINK_SESSION),
            'connections' => $household->connections($manager)->where('environment', $client->environment())
                ->where('status', '!=', 'disconnected')->orderBy('institution')->get(),
            'cash' => $cash->isEmpty() ? null : $cash->sum('balance'),
            'cards' => $cards->isEmpty() ? null : $cards->sum('balance'),
            'feeds' => $feeds,
            'transactions' => $transactions->paginate(25),
            ...app(Reconciliation::class)->summary($manager, household: true),
        ];
    }

    private function manager(): User
    {
        abort_unless(static::canAccess(), 403);

        return auth()->user();
    }

    private function attempt(callable $action): void
    {
        $this->resetErrorBag();
        try {
            $action();
        } catch (ModelNotFoundException) {
            abort(404);
        } catch (DomainException $error) {
            $this->addError('banking', $error->getMessage());
        }
    }
}
