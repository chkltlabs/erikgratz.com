<?php

namespace App\Services\Banking;

use App\Models\BankConnection;
use App\Models\User;
use ChkltLabs\LaravelPlaid\Connections;
use ChkltLabs\LaravelPlaid\Models\Connection;
use ChkltLabs\LaravelPlaid\PlaidApi;
use DomainException;
use Throwable;

final class PlaidClient
{
    public const HOUSEHOLD_LINK_SESSION = 'banking.household_link';

    public function __construct(private PlaidApi $api, private Connections $connections, private HouseholdBanking $household) {}

    public function environment(): string
    {
        return $this->api->environment();
    }

    public function configured(): bool
    {
        return $this->api->configured()
            && ($this->environment() !== 'sandbox' || app()->environment('local', 'testing'));
    }

    /** @return list<array{name: string, oauth: ?bool, transactions: bool, balance: bool}> */
    public function coverage(string $query): array
    {
        if (! $this->configured()) {
            throw new DomainException('Check your Plaid settings.');
        }

        $response = $this->api->searchInstitutions(trim($query));
        if (! is_array($response->institutions ?? null)) {
            throw new DomainException('Plaid did not return an institution list.');
        }

        return collect($response->institutions)->map(static fn (object $institution): array => [
            'name' => $institution->name,
            'oauth' => $institution->oauth ?? null,
            'transactions' => in_array('transactions', $institution->products, true),
            'balance' => in_array('balance', $institution->products, true),
        ])->all();
    }

    public function begin(User $user, string $returnUrl, ?int $connectionId = null): string
    {
        if (! $user->is_admin || ! $this->configured()) {
            throw new DomainException('Check your Plaid settings.');
        }

        $hosted = $this->connections->beginHostedLink($user, $returnUrl, $connectionId);
        session()->put('banking.link', $hosted['state']);

        return $hosted['url'];
    }

    public function finish(User $user, bool $retryWhilePending = false): BankConnection
    {
        $state = session('banking.link');
        if (! $user->is_admin || ! $this->configured() || ! is_string($state)) {
            throw new DomainException('Start a new Plaid Link session.');
        }

        return $this->complete($user, $state, 'banking.link', $retryWhilePending);
    }

    public function beginHousehold(User $manager, int $profileId, string $returnUrl, ?int $connectionId = null): string
    {
        $profile = $this->household->profile($manager, $profileId);
        if (! $this->configured()) {
            throw new DomainException('Check your Plaid settings.');
        }

        $hosted = $this->connections->beginHostedLink($profile, $returnUrl, $connectionId);
        session()->put(self::HOUSEHOLD_LINK_SESSION, ['manager' => $manager->id, 'profile' => $profile->id, 'state' => $hosted['state']]);

        return $hosted['url'];
    }

    public function finishHousehold(User $manager, bool $retryWhilePending = false): BankConnection
    {
        $pending = session(self::HOUSEHOLD_LINK_SESSION);
        if (! $this->household->canManage($manager) || ! $this->configured() || ($pending['manager'] ?? null) !== $manager->id) {
            throw new DomainException('Start a new Plaid Link session.');
        }

        $profile = $this->household->profile($manager, $pending['profile']);

        return $this->complete($profile, $pending['state'], self::HOUSEHOLD_LINK_SESSION, $retryWhilePending);
    }

    private function complete(User $user, string $state, string $sessionKey, bool $retryWhilePending): BankConnection
    {
        $connection = retry(
            $retryWhilePending ? [500, 1000] : 1,
            fn (): Connection => $this->connections->finishHostedLink($user, $state),
            when: fn (Throwable $error): bool => $error instanceof DomainException
                && $error->getMessage() === 'Waiting for Plaid. Finish the bank sign-in first, then try again.',
        );
        session()->forget($sessionKey);

        return BankConnection::forUser($user)->findOrFail($connection->id);
    }

    public function disconnect(BankConnection $connection): void
    {
        $connection->ledgerFeeds()->withoutGlobalScope('feedOwner')->update(['use_balance' => false, 'available_for_sync' => false]);
        $this->connections->disconnect($connection);
    }
}
