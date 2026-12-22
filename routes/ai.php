<?php

use App\Http\Controllers\RegisterPortholeClient;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

if (config('porthole.enabled')) {
    Mcp::oauthRoutes(registration: false);

    Route::post('/oauth/register', RegisterPortholeClient::class)->middleware('throttle:5,1')->name('mcp.oauth.register');
}

Route::prefix('oauth')->name('passport.')->group(function (): void {
    Route::post('/token', [AccessTokenController::class, 'issueToken'])->middleware('throttle:30,1')->name('token');

    Route::name('authorizations.')
        ->middleware(['web', 'auth:web', 'can:authorizePassport', 'throttle:30,1'])
        ->group(function (): void {
            Route::get('/authorize', [AuthorizationController::class, 'authorize'])->name('authorize');
            Route::post('/authorize', [ApproveAuthorizationController::class, 'approve'])->name('approve');
            Route::delete('/authorize', [DenyAuthorizationController::class, 'deny'])->name('deny');
        });
});
