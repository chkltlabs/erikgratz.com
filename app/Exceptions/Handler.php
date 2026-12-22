<?php

namespace App\Exceptions;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var array
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->shouldRenderJsonWhen(static fn (Request $request): bool => $request->is('api/*', 'mcp/porthole')
            || $request->expectsJson());

        $this->reportable(function (Throwable $e) {
            Log::error($e->getMessage(), [$e->getFile(), $e->getLine(), $e->getTraceAsString()]);
        });
    }
}
