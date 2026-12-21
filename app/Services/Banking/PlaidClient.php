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
    private const BANKS = ['Chase', 'Capital One', 'American Express'];

    public function environment(): string
    {
        return (string) config('services.plaid.environment');
    }

    public function banks(): array
    {
        if (! $this->configured()) {
            return [];
        }

        return array_values(array_intersect(self::BANKS, config('services.plaid.banks', [])));
    }

    private function configured(): bool
    {
        return in_array($this->environment(), ['sandbox', 'production'], true)
            && ($this->environment() !== 'sandbox' || app()->environment('local', 'testing'))
            && filled(config('services.plaid.client_id')) && filled(config('services.plaid.secret'));
    }

    public function begin(User $user, string $bank, string $returnUrl): string
    {
        if (! $user->is_admin || ! in_array($bank, $this->banks(), true)
            || ($this->environment() === 'production' && ! str_starts_with($returnUrl, 'https://'))) {
            throw new DomainException('Check your bank allowlist, HTTPS and server settings.');
        }

        $connection = $this->existing($user, $bank);
        $payload = [
            'client_name' => 'Erik Gratz',
            'language' => 'en',
            'country_codes' => ['US'],
            'user' => ['client_user_id' => (string) $user->id],
            'hosted_link' => ['completion_redirect_uri' => $returnUrl, 'url_lifetime_seconds' => 900],
        ];
        if ($connection?->access_token) {
            if ($connection->status === 'revoking') {
                throw new DomainException('Finish disconnecting before linking again.');
            }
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
            'owner' => $user->id, 'environment' => $this->environment(), 'institution' => $bank,
            'token' => $data['link_token'], 'expires' => now()->addMinutes(20)->timestamp,
            'update' => isset($payload['access_token']),
        ]));

        return $url;
    }

    private function existing(User $user, string $bank): ?BankConnection
    {
        return BankConnection::forUser($user)->where('institution', $bank)->where('environment', $this->environment())->first();
    }

    public function finish(User $user): BankConnection
    {
        $state = session()->has('banking.link') ? Crypt::decrypt(session('banking.link')) : null;
        if (! $user->is_admin || ! $state || $state['owner'] !== $user->id || $state['expires'] < now()->timestamp
            || $state['environment'] !== $this->environment() || ! in_array($state['institution'], $this->banks(), true)) {
            throw new DomainException('Cancel this session and start a new link.');
        }

        return Cache::lock('banking:link:'.$user->id, 60)->block(2, function () use ($user, $state): BankConnection {
            $response = $this->request('link/token/get', ['link_token' => $state['token']]);
            $session = collect($response['link_sessions'] ?? [])->firstWhere('finished_at', '!=', null);
            if (! $session) {
                throw new DomainException('Waiting for Plaid. Finish the bank sign-in first, then try again.');
            }
            $events = collect($session['events'] ?? []);
            $results = $session['results']['item_add_results'] ?? [];
            $result = $results[0] ?? [];
            $bank = $state['institution'];
            $connection = $this->existing($user, $bank);
            $id = $state['update'] ? $connection?->institution_id : ($result['institution']['institution_id'] ?? null);
            $oauth = $events->contains(fn (array $event): bool => $event['event_name'] === 'OPEN_OAUTH'
                && ($event['event_metadata']['institution_id'] ?? null) === $id);
            if (! $id || ! $oauth || $events->contains('event_name', 'SUBMIT_CREDENTIALS')
                || $connection?->status === 'revoking' || $state['update'] !== (bool) $connection?->access_token) {
                throw new DomainException('Bank-hosted sign-in could not be verified. No connection was accepted.');
            }

            if ($state['update']) {
                if (! $events->contains('event_name', 'HANDOFF')) {
                    throw new DomainException('The bank did not confirm reauthorization.');
                }
                $connection->update(['status' => 'ready']);
            } else {
                if (count($results) !== 1 || ($result['institution']['name'] ?? '') !== $bank || empty($result['public_token'])) {
                    throw new DomainException('Only the one selected institution can be connected.');
                }
                $token = $this->request('item/public_token/exchange', ['public_token' => $result['public_token']]);
                if (empty($token['access_token'])) {
                    throw new DomainException('Plaid could not complete the connection.');
                }
                $connection = BankConnection::updateOrCreate([
                    'user_id' => $user->id, 'environment' => $this->environment(), 'institution' => $bank,
                ], [
                    'access_token' => $token['access_token'], 'institution_id' => $id,
                    'status' => 'ready', 'cursor' => null, 'last_synced_at' => null,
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
