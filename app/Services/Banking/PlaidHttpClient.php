<?php

namespace App\Services\Banking;

use Illuminate\Support\Facades\Http;
use Laravel\Telescope\Telescope;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

final class PlaidHttpClient implements ClientInterface
{
    public function sendRequest(#[SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        return Telescope::withoutRecording(fn (): ResponseInterface => Http::acceptJson()
            ->withHeaders($request->getHeaders())
            ->withBody((string) $request->getBody(), $request->getHeaderLine('Content-Type'))
            ->withoutRedirecting()->connectTimeout(5)->timeout(20)
            ->send($request->getMethod(), (string) $request->getUri())->toPsrResponse());
    }
}
