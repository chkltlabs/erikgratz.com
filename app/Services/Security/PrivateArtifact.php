<?php

declare(strict_types=1);

namespace App\Services\Security;

use Chkltlabs\Decoy\Decoy;
use Chkltlabs\Decoy\Signal;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/** Only use of the planted identifier is observable. Filesystem reads need host monitoring. */
final class PrivateArtifact
{
    private const PATH = 'private/decoy/record.txt';

    private const DOMAIN = '@example.invalid';

    public function place(): void
    {
        if (! SecurityMonitor::enabled('artifact')) {
            return;
        }
        $email = substr(Decoy::identifier('artifact'), 0, 40).self::DOMAIN;
        if (! Storage::disk('local')->put(self::PATH, $email, 'private')) {
            throw new RuntimeException('Decoy artifact placement failed.');
        }
    }

    public function placed(): bool
    {
        try {
            return SecurityMonitor::enabled('artifact') && Storage::disk('local')->exists(self::PATH);
        } catch (Throwable) {
            return false;
        }
    }

    public function observe(#[\SensitiveParameter] string $email): void
    {
        if (! SecurityMonitor::enabled('artifact') || ! str_ends_with($email, self::DOMAIN)) {
            return;
        }
        try {
            $value = Storage::disk('local')->get(self::PATH);
        } catch (Throwable) {
            error_log('Decoy artifact unavailable');

            return;
        }
        if (is_string($value) && $value !== '' && hash_equals($value, $email)) {
            app(SecurityMonitor::class)->report(new Signal('artifact', 'identity', 'admin', true, false, substr(hash('sha256', $value), 0, 12)));
        }
    }
}
