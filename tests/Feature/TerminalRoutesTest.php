<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\CreatesApplication;

class TerminalRoutesTest extends BaseTestCase
{
    use CreatesApplication;

    #[Test]
    #[DataProvider('retiredTerminalRoutes')]
    public function retired_terminal_routes_return_404(string $method, string $uri): void
    {
        $this->json($method, $uri)->assertNotFound();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function retiredTerminalRoutes(): array
    {
        return [
            'snapshot' => ['GET', '/api/terminal/snapshot'],
            'contact' => ['POST', '/api/terminal/contact'],
            'fit' => ['POST', '/api/terminal/fit'],
        ];
    }
}
