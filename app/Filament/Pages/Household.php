<?php

namespace App\Filament\Pages;

use App\Models\Banking\BankFeedAccount;
use App\Models\User;
use App\Services\Banking\BankLedger;
use App\Services\Banking\HouseholdBanking;
use App\Services\Banking\PlaidClient;
use App\Services\Banking\PlaidSync;
use App\Services\Banking\Reconciliation;
use BackedEnum;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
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

    public function mapBalanceAction(): Action
    {
        return Action::make('mapBalance')
            ->label('Map balance')
            ->color('gray')
            ->size('sm')
            ->modalHeading('Map balance source')
            ->modalSubmitActionLabel('Save')
            ->fillForm(function (array $arguments): array {
                $feed = $this->mappingFeed($arguments);

                return [
                    'target' => $feed->associated_id ? $feed->associated_type.':'.$feed->associated_id : null,
                    'use_balance' => $feed->use_balance,
                ];
            })
            ->schema(function (array $arguments, BankLedger $ledger): array {
                $feed = $this->mappingFeed($arguments);
                $targets = $ledger->mappingTargets($feed->user, $feed->kind);
                $canPublish = $ledger->canPublishBalance($feed);

                return [
                    Select::make('target')
                        ->label($feed->kind === 'card' ? 'Card' : 'Account')
                        ->options($targets)
                        ->in($targets->keys()->all())
                        ->placeholder('Unlinked')
                        ->searchable()
                        ->live(),
                    Toggle::make('use_balance')
                        ->label('Update dashboard')
                        ->helperText($canPublish
                            ? 'Use the feed balance on the legacy dashboard.'
                            : 'A successful production sync with a balance is required.')
                        ->disabled(fn (Get $get): bool => ! $canPublish || blank($get('target'))),
                ];
            })
            ->successNotificationTitle('Balance settings saved')
            ->action(function (array $arguments, array $data, BankLedger $ledger, Action $action): void {
                $feed = $this->mappingFeed($arguments);
                try {
                    $ledger->map($feed->user, $feed->id, $data['target'] ?? '', (bool) ($data['use_balance'] ?? false));
                } catch (DomainException $error) {
                    $action->failureNotificationTitle($error->getMessage())->sendFailureNotification();
                    $action->halt();
                }

                $action->success();
            });
    }

    public function matchPaymentAction(): Action
    {
        return Action::make('matchPayment')
            ->label('Match payment')
            ->color('gray')
            ->size('sm')
            ->successNotificationTitle('Payment matched')
            ->action(function (array $arguments, Reconciliation $reconciliation, Action $action): void {
                $ids = validator($arguments, ['debit' => 'required|string', 'credit' => 'required|string'])->validate();
                try {
                    $reconciliation->pair($this->manager(), $ids['debit'], $ids['credit'], household: true);
                } catch (DomainException $error) {
                    $action->failureNotificationTitle($error->getMessage())->failure();

                    return;
                }

                $action->success();
            });
    }

    public function acceptMatchedPayments(Reconciliation $reconciliation): void
    {
        $reconciliation->acceptHouseholdMatches($this->manager());
    }

    public function undoPaymentAction(): Action
    {
        return Action::make('undoPayment')
            ->label('Undo match')
            ->color('gray')
            ->size('sm')
            ->successNotificationTitle('Payment match undone')
            ->action(function (array $arguments, Reconciliation $reconciliation, Action $action): void {
                $id = validator($arguments, ['pair' => 'required|uuid'])->validate()['pair'];
                $reconciliation->undo($this->manager(), $id, household: true);
                $action->success();
            });
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $manager = $this->manager();
        $household = app(HouseholdBanking::class);
        $client = app(PlaidClient::class);
        $profiles = $household->profiles($manager);
        $selected = $profiles->find($this->profile);
        $feeds = $household->feeds($manager)->with(['user', 'associated.user'])->orderBy('name')->get();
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

    /** @param array<string, mixed> $arguments */
    private function mappingFeed(array $arguments): BankFeedAccount
    {
        $id = $arguments['feed'] ?? null;
        abort_unless(is_string($id), 404);

        $feed = app(HouseholdBanking::class)->feeds($this->manager())->where('source', 'plaid')
            ->with(['user', 'connection'])->find($id);
        abort_if($feed === null, 404);

        return $feed;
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
