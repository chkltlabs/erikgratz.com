<?php

namespace App\Services\Banking;

use ChkltLabs\LaravelPlaid\LaravelTransport;
use Laravel\Telescope\Telescope;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

final class PlaidHttpClient extends LaravelTransport
{
    public function sendRequest(#[SensitiveParameter] RequestInterface $request): ResponseInterface
    {
        return Telescope::withoutRecording(fn (): ResponseInterface => parent::sendRequest($request));
    }
}
