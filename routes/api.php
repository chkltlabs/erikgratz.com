<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Http\Middleware\CheckToken;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

Route::middleware(['auth:api', CheckToken::using('profile:read')])->get('/user', function (Request $request): array {
    return $request->user()->only(['id', 'name', 'email', 'email_verified_at', 'created_at', 'updated_at']);
});
