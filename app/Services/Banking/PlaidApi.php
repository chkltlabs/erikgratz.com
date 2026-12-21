<?php

namespace App\Services\Banking;

use ChkltLabs\Plaid\Entities\User;
use ChkltLabs\Plaid\Plaid;
use ChkltLabs\Plaid\PlaidRequestException;
use DomainException;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Http\Client\ConnectionException;
use JsonException;
use SensitiveParameter;
use UnexpectedValueException;

final class PlaidApi
{
    private ?Plaid $sdk = null;

    public function __construct(private PlaidHttpClient $http) {}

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

    public function searchInstitutions(string $query): array
    {
        return $this->call(fn (Plaid $sdk): object => $sdk->institutions->find($query, ['US']));
    }

    public function createLink(string $userId, string $returnUrl, #[SensitiveParameter] ?string $accessToken): array
    {
        $newConnection = $accessToken === null;

        return $this->call(fn (Plaid $sdk): object => $sdk->tokens->create(
            'Erik Gratz',
            'en',
            ['US'],
            new User($userId),
            products: $newConnection ? ['transactions'] : null,
            access_token: $accessToken,
            hosted_link: ['completion_redirect_uri' => $returnUrl, 'url_lifetime_seconds' => 900],
            transactions: $newConnection ? ['days_requested' => 90] : null,
            enable_multi_item_link: $newConnection ? false : null,
        ));
    }

    public function linkDetails(#[SensitiveParameter] string $linkToken): array
    {
        return $this->call(fn (Plaid $sdk): object => $sdk->tokens->get($linkToken));
    }

    public function exchangeToken(#[SensitiveParameter] string $publicToken): array
    {
        return $this->call(fn (Plaid $sdk): object => $sdk->items->exchangeToken($publicToken));
    }

    public function accounts(#[SensitiveParameter] string $accessToken): array
    {
        return $this->call(fn (Plaid $sdk): object => $sdk->accounts->list($accessToken));
    }

    public function transactions(#[SensitiveParameter] string $accessToken, #[SensitiveParameter] ?string $cursor): array
    {
        return $this->call(fn (Plaid $sdk): object => $sdk->transactions->sync($accessToken, $cursor, 500));
    }

    public function removeItem(#[SensitiveParameter] string $accessToken): void
    {
        $this->call(fn (Plaid $sdk): object => $sdk->items->remove($accessToken));
    }

    private function call(callable $action): array
    {
        if (! $this->configured()) {
            throw new DomainException('Plaid is disabled. Check server settings.');
        }

        try {
            $response = $action($this->sdk());
            if (get_object_vars($response) === []) {
                throw new UnexpectedValueException;
            }

            return json_decode(json_encode($response, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        } catch (PlaidRequestException $error) {
            $code = $error->getLogContext()['error_code'] ?? null;
            throw new DomainException(match ($code) {
                'ITEM_LOGIN_REQUIRED' => 'Reauthorize this bank before syncing again.',
                'PRODUCT_NOT_READY' => 'Transactions are still being prepared. Sync again shortly.',
                default => 'Plaid could not complete the request. Check the connection and try again.',
            }, $code === 'ITEM_LOGIN_REQUIRED' ? 401 : 0);
        } catch (ConnectionException) {
            throw new DomainException('Plaid is unavailable. Try again later.');
        } catch (JsonException|UnexpectedValueException) {
            throw new DomainException('Plaid returned an invalid response.');
        }
    }

    private function sdk(): Plaid
    {
        if ($this->sdk !== null) {
            return $this->sdk;
        }

        $sdk = new Plaid(
            config('services.plaid.client_id'),
            config('services.plaid.secret'),
            $this->environment(),
            strictResponses: true,
        );
        $factory = new HttpFactory;
        $sdk->setRequestFactory($factory);
        $sdk->setStreamFactory($factory);
        $sdk->setHttpClient($this->http);

        return $this->sdk = $sdk;
    }
}
