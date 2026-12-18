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
 * Paper and OpenBrain use Laravel's `/up` endpoint. Brain exposes JSON at
 * `/health` and has no homepage. Horizon uses its master supervisor status.
 * Telescope has a homepage and no health check.
 */
class UtilityLinkStatus
{
    public const CACHE_KEY = 'dashboard.utility-links';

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
                'health' => 'https://paper.erikgratz.com/up',
                'json' => false,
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
     * @return array<string, ?string>
     */
    private function probe(array $definitions): array
    {
        $statuses = [];
        $http = [];

        foreach ($definitions as $definition) {
            if ($definition['health'] === null) {
                $statuses[$definition['key']] = null;

                continue;
            }

            if ($definition['health'] === 'horizon') {
                $statuses[$definition['key']] = $this->horizonStatus();

                continue;
            }

            $http[] = $definition;
        }

        $responses = Http::pool(function (Pool $pool) use ($http): void {
            foreach ($http as $definition) {
                $pool->as($definition['key'])
                    ->timeout(self::TIMEOUT_SECONDS)
                    ->connectTimeout(self::TIMEOUT_SECONDS)
                    ->withoutRedirecting()
                    ->withUserAgent('ErikGratzAdmin/utility-links')
                    ->get($definition['health']);
            }
        }, concurrency: count($http));

        foreach ($http as $definition) {
            $statuses[$definition['key']] = $this->interpretHttp(
                $responses[$definition['key']],
                $definition['json'],
            );
        }

        return $statuses;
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
     * @return array{key: string, label: string, url: ?string, external: bool, status: ?string, status_label: ?string, badge_color: string, tooltip: string}
     */
    private function present(array $definition, ?string $status): array
    {
        $statusLabel = $this->statusLabel($definition['key'], $status);

        return [
            'key' => $definition['key'],
            'label' => $definition['label'],
            'url' => $definition['url'],
            'external' => $definition['external'],
            'status' => $status,
            'status_label' => $statusLabel,
            'badge_color' => $this->badgeColor($status),
            'tooltip' => $this->tooltip($definition['label'], $statusLabel),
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
