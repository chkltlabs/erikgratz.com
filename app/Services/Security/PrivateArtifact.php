<?php

declare(strict_types=1);

namespace App\Services\Security;

use Chkltlabs\Decoy\Decoy;
use Chkltlabs\Decoy\Signal;
use Illuminate\Support\Facades\Storage;

final class PrivateArtifact
{
    private const PATH = 'private/decoy/record.txt';

    public function place(): void
    {
        if (SecurityMonitor::enabled('artifact')) {
            Storage::disk('local')->put(self::PATH, Decoy::identifier('artifact'));
        }
    }

    public function read(): ?string
    {
        if (! SecurityMonitor::enabled('artifact')) {
            return null;
        }
        $value = Storage::disk('local')->get(self::PATH);
        if ($value !== null) {
            app(SecurityMonitor::class)->report(new Signal('artifact', 'resource', 'internal', true, false, substr(hash('sha256', $value), 0, 12)));
        }

        return $value;
    }
}
