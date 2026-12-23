<?php

namespace App\Filament\Concerns;

use App\Models\Account;
use App\Models\Banking\BankFeedAccount as Feed;
use App\Models\Card;
use App\Services\Banking\BankLedger;
use DomainException;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection as TargetCollection;

trait InteractsWithBalanceSources
{
    /** @var array<string, string> */
    public array $mapping = [];

    /** @var array<string, bool> */
    public array $publish = [];

    abstract protected function balanceSourceQuery(): Builder;

    public function mapFeed(string $id, BankLedger $ledger): void
    {
        $errorKey = 'balanceSource.'.$id;
        $this->resetErrorBag($errorKey);
        $feed = $this->balanceSourceQuery()->with('user')->find($id);
        abort_if($feed === null, 404);

        $target = $feed->source === 'plaid' ? ($this->mapping[$id] ?? $this->savedMapping($feed)) : $this->savedMapping($feed);
        if (! is_string($target)) {
            $this->addError($errorKey, 'Select a bank account or credit card.');

            return;
        }

        try {
            $ledger->map($feed->user, $id, $target, ($this->publish[$id] ?? $feed->use_balance) === true);
        } catch (ModelNotFoundException) {
            $this->addError($errorKey, 'The selected dashboard account is unavailable.');

            return;
        } catch (DomainException $error) {
            $this->addError($errorKey, $error->getMessage());

            return;
        }

        unset($this->mapping[$id], $this->publish[$id]);
        Notification::make()->title('Balance settings saved')->success()->send();
    }

    /**
     * @param  Collection<int, Feed>  $feeds
     * @param  array<int, array<string, TargetCollection<string, Account|Card>>>  $targets
     * @return list<array{feed: Feed, options: TargetCollection<string, Account|Card>, target: Account|Card|null, canToggleUpdates: bool}>
     */
    protected function balanceSourceRows(Collection $feeds, array $targets = []): array
    {
        $ledger = app(BankLedger::class);
        $rows = [];

        foreach ($feeds->loadMissing(['user', 'connection', 'associated.user']) as $feed) {
            $associated = $feed->associated?->user_id === $feed->user_id ? $feed->associated : null;
            $this->mapping[$feed->id] ??= $associated ? $this->savedMapping($feed) : '';
            $this->publish[$feed->id] ??= $feed->use_balance;
            $options = $feed->source === 'plaid'
                ? ($targets[$feed->user_id][$feed->kind] ??= $ledger->mappingTargets($feed->user, $feed->kind))
                : collect();
            $selection = $this->mapping[$feed->id];
            $target = $feed->source === 'plaid' ? $options->get(is_string($selection) ? $selection : '') : $associated;

            $rows[] = [
                'feed' => $feed,
                'options' => $options,
                'target' => $target,
                'canToggleUpdates' => $target !== null && ($feed->use_balance || $ledger->canPublishBalance($feed)),
            ];
        }

        return $rows;
    }

    private function savedMapping(Feed $feed): string
    {
        return $feed->associated_id ? $feed->associated_type.':'.$feed->associated_id : '';
    }
}
