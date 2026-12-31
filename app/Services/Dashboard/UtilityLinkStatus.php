<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Throwable;

/**
 * Homepage links and health for the admin dashboard utility row.
 *
 * Paper uses a read-only summary. OpenBrain uses `/up`. Brain exposes JSON at
 * `/health` and has no homepage. Horizon uses its master supervisor status.
 * Telescope has a homepage and no health check.
 */
class UtilityLinkStatus
{
    public const CACHE_KEY = 'dashboard.utility-links.v2';

    private const CACHE_SECONDS = 30;

    private const TIMEOUT_SECONDS = 2;

    /**
     * @return list<array{
     *     key: string,
     *     label: string,
     *     url: ?string,
     *     external: bool,
     *     status: ?string,
     *     status_label: ?string,
     *     badge_color: string,
     *     tooltip: string
     * }>
     */
    public function links(): array
    {
        /** @var list<array{key: string, label: string, url: ?string, external: bool, status: ?string, status_label: ?string, badge_color: string, tooltip: string}> $links */
        $links = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn (): array => $this->freshLinks());

        return $links;
    }

    /**
     * @return list<array{key: string, label: string, url: ?string, external: bool, status: ?string, status_label: ?string, badge_color: string, tooltip: string}>
     */
    private function freshLinks(): array
    {
        $definitions = $this->definitions();
        $health = $this->probe($definitions);

        return array_map(
            fn (array $definition): array => $this->present($definition, $health[$definition['key']]),
            $definitions,
        );
    }

    /**
     * @return list<array{key: string, label: string, url: ?string, external: bool, health: ?string, json: bool}>
     */
    private function definitions(): array
    {
        return [
            [
                'key' => 'paper',
                'label' => 'Paper',
                'url' => 'https://paper.erikgratz.com',
                'external' => true,
                'health' => 'https://paper.erikgratz.com/health/summary',
                'json' => true,
            ],
            [
                'key' => 'brain',
                'label' => 'Brain',
                'url' => null,
                'external' => false,
                'health' => 'https://brain.erikgratz.com/health',
                'json' => true,
            ],
            [
                'key' => 'openbrain',
                'label' => 'OpenBrain',
                'url' => 'https://openbrain.erikgratz.com',
                'external' => true,
                'health' => 'https://openbrain.erikgratz.com/up',
                'json' => false,
            ],
            [
                'key' => 'telescope',
                'label' => 'Telescope',
                'url' => '/'.ltrim((string) config('telescope.path'), '/'),
                'external' => false,
                'health' => null,
                'json' => false,
            ],
            [
                'key' => 'horizon',
                'label' => 'Horizon',
                'url' => '/'.ltrim((string) config('horizon.path'), '/'),
                'external' => false,
                'health' => 'horizon',
                'json' => false,
            ],
        ];
    }

    /**
     * @param  list<array{key: string, label: string, url: ?string, external: bool, health: ?string, json: bool}>  $definitions
     * @return array<string, array{status: ?string, label?: string, details?: string}>
     */
    private function probe(array $definitions): array
    {
        $statuses = [];
        $http = [];
        $path = config('services.paper.health_token_file');
        $token = is_string($path) && is_file($path) && ! is_link($path)
            ? trim((string) @file_get_contents($path, false, null, 0, 68)) : '';

        foreach ($definitions as $definition) {
            if ($definition['key'] === 'paper' && ! preg_match('/^[a-f0-9]{64}$/D', $token)) {
                $statuses['paper'] = $this->unverifiedPaper('Health credential unavailable');

                continue;
            }

            if ($definition['health'] === null) {
                $statuses[$definition['key']] = ['status' => null];

                continue;
            }

            if ($definition['health'] === 'horizon') {
                $statuses[$definition['key']] = ['status' => $this->horizonStatus()];

                continue;
            }

            $http[] = $definition;
        }

        $responses = Http::pool(function (Pool $pool) use ($http, $token): void {
            foreach ($http as $definition) {
                $request = $pool->as($definition['key'])
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->connectTimeout(self::TIMEOUT_SECONDS)
                    ->withoutRedirecting()
                    ->withUserAgent('ErikGratzAdmin/utility-links');

                if ($definition['key'] === 'paper') {
                    $request->acceptJson()->withToken($token);
                }

                $request->get($definition['health']);
            }
        }, concurrency: count($http));

        foreach ($http as $definition) {
            $key = $definition['key'];
            $statuses[$key] = $key === 'paper'
                ? $this->paperStatus($responses[$key])
                : ['status' => $this->interpretHttp($responses[$key], $definition['json'])];
        }

        return $statuses;
    }

    /** @return array{status: string, label: string, details: string} */
    private function unverifiedPaper(string $details): array
    {
        return ['status' => 'warning', 'label' => 'Unknown', 'details' => $details];
    }

    /** @return array{status: string, label?: string, details?: string} */
    private function paperStatus(mixed $response): array
    {
        if (! $response instanceof Response) {
            return ['status' => 'down', 'details' => 'Health check could not connect'];
        }
        if (in_array($response->status(), [401, 403, 429], true)) {
            return $this->unverifiedPaper($response->status() === 429 ? 'Health check rate limited' : 'Health credential rejected');
        }
        if (! in_array($response->status(), [200, 503], true)) {
            return ['status' => 'down', 'details' => 'Health check returned HTTP '.$response->status()];
        }

        $report = $response->json();
        $now = now()->timestamp;
        $asof = $report['asof'] ?? null;
        if (! is_int($asof) || $asof < $now - 90 || $asof > $now + 10) {
            return $response->status() === 503
                ? ['status' => 'down', 'details' => 'Health service unavailable']
                : $this->unverifiedPaper('Missing or stale health report');
        }

        $errors = $report['errors'] ?? null;
        $warnings = $report['warnings'] ?? null;
        if (! is_array($errors) || ! array_is_list($errors) || ! is_array($warnings) || ! array_is_list($warnings)) {
            return $this->unverifiedPaper('Invalid health report');
        }
        $details = [];
        foreach ([...$errors, ...$warnings] as $reason) {
            if (! is_string($reason) || trim($reason) === '') {
                return $this->unverifiedPaper('Invalid health report');
            }
            $details[] = str($reason)->squish()->limit(150)->toString();
        }

        return match ([$response->status(), $report['status'] ?? null, (bool) $errors, (bool) $warnings]) {
            [200, 'healthy', false, false] => ['status' => 'ok'],
            [200, 'degraded', false, true] => ['status' => 'warning', 'details' => implode("\n", $details)],
            [503, 'unhealthy', true, true], [503, 'unhealthy', true, false] => ['status' => 'down', 'label' => 'Unhealthy', 'details' => implode("\n", $details)],
            default => $this->unverifiedPaper('Inconsistent health report'),
        };
    }

    private function interpretHttp(mixed $response, bool $json): string
    {
        if (! $response instanceof Response) {
            return 'down';
        }

        if (! $response->successful()) {
            return 'down';
        }

        if (! $json) {
            return 'ok';
        }

        $status = $response->json('status');

        if (! is_string($status)) {
            return 'down';
        }

        if (strtolower($status) !== 'ok') {
            return 'down';
        }

        $upstream = $response->json('upstream.status');

        if (! is_string($upstream)) {
            if ($upstream === null) {
                return 'ok';
            }

            return 'warning';
        }

        if (strtolower($upstream) === 'ok') {
            return 'ok';
        }

        return 'warning';
    }

    private function horizonStatus(): string
    {
        try {
            $masters = app(MasterSupervisorRepository::class)->all();
        } catch (Throwable) {
            return 'down';
        }

        if (! is_array($masters)) {
            return 'down';
        }

        if ($masters === []) {
            return 'down';
        }

        foreach ($masters as $master) {
            if (is_object($master) && ($master->status ?? null) === 'paused') {
                return 'warning';
            }
        }

        return 'ok';
    }

    /**
     * @param  array{key: string, label: string, url: ?string, external: bool, health: ?string, json: bool}  $definition
     * @param  array{status: ?string, label?: string, details?: string}  $check
     * @return array{key: string, label: string, url: ?string, external: bool, status: ?string, status_label: ?string, badge_color: string, tooltip: string}
     */
    private function present(array $definition, array $check): array
    {
        $status = $check['status'];
        $statusLabel = $check['label'] ?? $this->statusLabel($definition['key'], $status);

        return [
            'key' => $definition['key'],
            'label' => $definition['label'],
            'url' => $definition['url'],
            'external' => $definition['external'],
            'status' => $status,
            'status_label' => $statusLabel,
            'badge_color' => $this->badgeColor($status),
            'tooltip' => $this->tooltip($definition['label'], $statusLabel).(isset($check['details']) ? "\n".$check['details'] : ''),
        ];
    }

    private function statusLabel(string $key, ?string $status): ?string
    {
        if ($status === null) {
            return null;
        }

        if ($status === 'warning' && $key === 'horizon') {
            return 'Paused';
        }

        return match ($status) {
            'ok' => 'Up',
            'warning' => 'Degraded',
            'down' => 'Down',
        };
    }

    private function badgeColor(?string $status): string
    {
        return match ($status) {
            'ok' => 'success',
            'warning' => 'warning',
            'down' => 'danger',
            null => 'gray',
        };
    }

    private function tooltip(string $label, ?string $statusLabel): string
    {
        if ($statusLabel === null) {
            return $label;
        }

        return $label.' is '.strtolower($statusLabel);
    }
}
