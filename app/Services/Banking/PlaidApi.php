<?php

namespace App\Services\Banking;

use ChkltLabs\Plaid\Entities\User;
use ChkltLabs\Plaid\Environment;
use ChkltLabs\Plaid\Exceptions\ApiException;
use ChkltLabs\Plaid\Exceptions\InvalidRequestException;
use ChkltLabs\Plaid\Exceptions\InvalidResponseException;
use ChkltLabs\Plaid\Exceptions\TransportException;
use ChkltLabs\Plaid\Plaid;
use ChkltLabs\Plaid\Requests\LinkTokenRequest;
use ChkltLabs\Plaid\Responses\ExchangeTokenResponse;
use ChkltLabs\Plaid\Responses\LinkTokenResponse;
use ChkltLabs\Plaid\Responses\TransactionSyncPage;
use DomainException;
use GuzzleHttp\Psr7\HttpFactory;
use SensitiveParameter;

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

    public function searchInstitutions(string $query): object
    {
        return $this->call(fn (Plaid $sdk): object => $sdk->institutions->find($query, ['US']));
    }

    public function createLink(string $userId, string $returnUrl, #[SensitiveParameter] ?string $accessToken): LinkTokenResponse
    {
        return $this->call(function (Plaid $sdk) use ($userId, $returnUrl, $accessToken): LinkTokenResponse {
            $fields = [
                'client_name' => 'Erik Gratz',
                'language' => 'en',
                'country_codes' => ['US'],
                'user' => (new User($userId))->toArray(),
                'hosted_link' => ['completion_redirect_uri' => $returnUrl, 'url_lifetime_seconds' => 900],
            ];

            if ($accessToken !== null) {
                $fields['access_token'] = $accessToken;
            } else {
                $fields['products'] = ['transactions'];
                $fields['transactions'] = ['days_requested' => 90];
                $fields['enable_multi_item_link'] = false;
            }

            return $sdk->tokens->create(LinkTokenRequest::fromArray($fields));
        });
    }

    public function linkDetails(#[SensitiveParameter] string $linkToken): object
    {
        return $this->call(fn (Plaid $sdk): object => $sdk->tokens->get($linkToken));
    }

    public function exchangeToken(#[SensitiveParameter] string $publicToken): ExchangeTokenResponse
    {
        return $this->call(fn (Plaid $sdk): ExchangeTokenResponse => $sdk->items->exchangeToken($publicToken));
    }

    public function accounts(#[SensitiveParameter] string $accessToken): object
    {
        return $this->call(fn (Plaid $sdk): object => $sdk->accounts->list($accessToken));
    }

    public function transactions(#[SensitiveParameter] string $accessToken, #[SensitiveParameter] ?string $cursor): TransactionSyncPage
    {
        return $this->call(fn (Plaid $sdk): TransactionSyncPage => $sdk->transactions->sync($accessToken, $cursor, 500));
    }

    public function removeItem(#[SensitiveParameter] string $accessToken): void
    {
        $this->call(fn (Plaid $sdk): object => $sdk->items->remove($accessToken));
    }

    /**
     * @template T of object
     *
     * @param  callable(Plaid): T  $action
     * @return T
     */
    private function call(callable $action): object
    {
        if (! $this->configured()) {
            throw new DomainException('Plaid is disabled. Check server settings.');
        }

        try {
            $response = $action($this->sdk());
            if (get_object_vars($response) === []) {
                throw new DomainException('Plaid returned an invalid response.');
            }

            return $response;
        } catch (ApiException $error) {
            $code = $error->errorCode();
            throw new DomainException(match ($code) {
                'ITEM_LOGIN_REQUIRED' => 'Reauthorize this bank before syncing again.',
                'PRODUCT_NOT_READY' => 'Transactions are still being prepared. Sync again shortly.',
                default => 'Plaid could not complete the request. Check the connection and try again.',
            }, $code === 'ITEM_LOGIN_REQUIRED' ? 401 : 0);
        } catch (TransportException) {
            throw new DomainException('Plaid is unavailable. Try again later.');
        } catch (InvalidResponseException) {
            throw new DomainException('Plaid returned an invalid response.');
        } catch (InvalidRequestException) {
            throw new DomainException('Check your Plaid settings and try again.');
        }
    }

    private function sdk(): Plaid
    {
        if ($this->sdk !== null) {
            return $this->sdk;
        }

        $factory = new HttpFactory;

        return $this->sdk = new Plaid(
            config('services.plaid.client_id'),
            config('services.plaid.secret'),
            Environment::from($this->environment()),
            httpClient: $this->http,
            requestFactory: $factory,
            streamFactory: $factory,
        );
    }
}
