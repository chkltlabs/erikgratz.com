<?php

namespace App\Services\Banking;

use ChkltLabs\LaravelPlaid\LaravelTransport;
use ChkltLabs\Plaid\Generated\Products;
use GuzzleHttp\Psr7\Utils;
use Laravel\Telescope\Telescope;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

final class PlaidHttpClient extends LaravelTransport
{
    public function sendRequest(#[SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        // Laravel Plaid 1.1 hardcodes Link products for both new and repair sessions.
        if (config('services.plaid.liabilities_enabled') && $request->getUri()->getPath() === '/link/token/create') {
            $fields = json_decode((string) $request->getBody(), false, flags: JSON_THROW_ON_ERROR);
            $fields->additional_consented_products = [Products::Liabilities];
            $request = $request->withoutHeader('Content-Length')
                ->withBody(Utils::streamFor(json_encode($fields, JSON_THROW_ON_ERROR)));
        }

        return Telescope::withoutRecording(fn (): ResponseInterface => parent::sendRequest($request));
    }
}
