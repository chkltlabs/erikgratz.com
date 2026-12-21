<?php

namespace App\Services\Banking;

use App\Models\BankConnection;
use App\Models\User;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Laravel\Telescope\Telescope;

final class PlaidClient
{
    public function environment(): string
    {
        return (string) config('services.plaid.environment');
    }

    public function configured(): bool
    {
        return in_array($this->environment(), ['sandbox', 'production'], true)
            && ($this->environment() !== 'sandbox' || app()->environment('local', 'testing'))
            && filled(config('services.plaid.client_id')) && filled(config('services.plaid.secret'));
    }

    /** @return list<array{name: string, oauth: ?bool, transactions: bool, balance: bool}> */
    public function coverage(string $query): array
    {
        $response = $this->request('institutions/search', [
            'query' => trim($query), 'country_codes' => ['US'], 'products' => null,
        ]);

        return collect($response['institutions'])->map(static fn (array $institution): array => [
            'name' => $institution['name'],
            'oauth' => $institution['oauth'] ?? null,
            'transactions' => in_array('transactions', $institution['products'], true),
            'balance' => in_array('balance', $institution['products'], true),
        ])->all();
    }

    public function begin(User $user, string $returnUrl, ?int $connectionId = null): string
    {
        if (! $user->is_admin || ! $this->configured()
            || ($this->environment() === 'production' && ! str_starts_with($returnUrl, 'https://'))) {
            throw new DomainException('Check your Plaid settings and HTTPS return URL.');
        }

        $payload = [
            'client_name' => 'Erik Gratz',
            'language' => 'en',
            'country_codes' => ['US'],
            'user' => ['client_user_id' => (string) $user->id],
            'hosted_link' => ['completion_redirect_uri' => $returnUrl, 'url_lifetime_seconds' => 900],
        ];
        if ($connectionId !== null) {
            $connection = $this->connectionForUpdate($user, $connectionId);
            $payload['access_token'] = $connection->access_token;
        } else {
            $payload['products'] = ['transactions'];
            $payload['transactions'] = ['days_requested' => 90];
        }

        $data = $this->request('link/token/create', $payload);
        $url = $data['hosted_link_url'] ?? '';
        if (! preg_match('~^https://secure\.plaid\.com/hl/[a-zA-Z0-9_-]+(?:\?.*)?$~D', $url) || empty($data['link_token'])) {
            throw new DomainException('Plaid did not return a valid secure link.');
        }
        session()->put('banking.link', Crypt::encrypt([
            'owner' => $user->id, 'environment' => $this->environment(), 'connection_id' => $connectionId,
            'token' => $data['link_token'], 'expires' => now()->addMinutes(20)->timestamp,
            'institution_id' => $connection->institution_id ?? null,
        ]));

        return $url;
    }

    private function connectionForUpdate(User $user, int $id): BankConnection
    {
        return BankConnection::forUser($user)->where('environment', $this->environment())
            ->where('status', 'reauthorize')->whereNotNull('access_token')->findOrFail($id);
    }

    public function finish(User $user): BankConnection
    {
        $state = session()->has('banking.link') ? Crypt::decrypt(session('banking.link')) : null;
        if (! $user->is_admin || ! $state || $state['owner'] !== $user->id || $state['expires'] < now()->timestamp
            || $state['environment'] !== $this->environment() || ! array_key_exists('connection_id', $state)) {
            throw new DomainException('Cancel this session and start a new link.');
        }

        return Cache::lock('banking:link:'.$user->id, 60)->block(2, function () use ($user, $state): BankConnection {
            $response = $this->request('link/token/get', ['link_token' => $state['token']]);
            $session = collect($response['link_sessions'] ?? [])->firstWhere('finished_at', '!=', null);
            if (! $session) {
                throw new DomainException('Waiting for Plaid. Finish the bank sign-in first, then try again.');
            }
            if ($state['connection_id'] !== null) {
                $connection = $this->connectionForUpdate($user, $state['connection_id']);
                $handoff = collect($session['events'] ?? [])->firstWhere('event_name', 'HANDOFF');
                if (! $handoff || $connection->institution_id !== $state['institution_id']
                    || ($handoff['event_metadata']['institution_id'] ?? $state['institution_id']) !== $connection->institution_id) {
                    throw new DomainException('Plaid did not confirm reauthorization for this connection.');
                }
                $connection->update(['status' => 'ready']);
            } else {
                $results = $session['results']['item_add_results'] ?? [];
                $result = $results[0] ?? [];
                $institution = $result['institution'] ?? [];
                if (count($results) !== 1 || blank($institution['institution_id'] ?? null)
                    || blank($institution['name'] ?? null) || blank($result['public_token'] ?? null)) {
                    throw new DomainException('Plaid did not return a completed bank connection.');
                }
                $token = $this->request('item/public_token/exchange', ['public_token' => $result['public_token']]);
                if (empty($token['access_token']) || empty($token['item_id'])) {
                    throw new DomainException('Plaid could not complete the connection.');
                }
                $connection = BankConnection::updateOrCreate([
                    'user_id' => $user->id, 'environment' => $this->environment(),
                    'plaid_item_key' => hash('sha256', $token['item_id']),
                ], [
                    'institution' => $institution['name'], 'institution_id' => $institution['institution_id'],
                    'access_token' => $token['access_token'], 'status' => 'ready',
                ]);
            }
            session()->forget('banking.link');

            return $connection;
        });
    }

    public function disconnect(BankConnection $connection): void
    {
        $connection->update(['status' => 'revoking']);
        $connection->accounts()->update(['use_balance' => false, 'available_for_sync' => false]);
        if ($connection->access_token) {
            if ($connection->environment !== $this->environment()) {
                throw new DomainException('Restore the original Plaid environment to finish revoking this connection.');
            }
            $this->request('item/remove', ['access_token' => $connection->access_token]);
        }
        $connection->update(['access_token' => null, 'cursor' => null, 'status' => 'disconnected']);
    }

    public function request(string $endpoint, #[\SensitiveParameter] array $payload): array
    {
        if (! $this->configured()) {
            throw new DomainException('Plaid is disabled. Check server settings.');
        }

        try {
            $response = Telescope::withoutRecording(fn () => Http::acceptJson()
                ->withHeaders(['PLAID-CLIENT-ID' => config('services.plaid.client_id'), 'PLAID-SECRET' => config('services.plaid.secret')])
                ->withoutRedirecting()->connectTimeout(5)->timeout(20)
                ->post('https://'.$this->environment().'.plaid.com/'.$endpoint, $payload));
        } catch (ConnectionException) {
            throw new DomainException('Plaid is unavailable. Try again later.');
        }

        if (! $response->successful() || ! is_array($response->json())) {
            throw new DomainException(match ($response->json('error_code')) {
                'ITEM_LOGIN_REQUIRED' => 'Reauthorize this bank before syncing again.',
                'PRODUCT_NOT_READY' => 'Transactions are still being prepared. Sync again shortly.',
                default => 'Plaid could not complete the request. Check the connection and try again.',
            }, $response->json('error_code') === 'ITEM_LOGIN_REQUIRED' ? 401 : 0);
        }

        return $response->json();
    }
}
