<?php

namespace App\Providers;

use App\Ai\Retrieval\EmbeddingSpec;
use App\Database\PgsqlMigrationHooks;
use App\Models\Account;
use App\Models\Card;
use App\Models\LoanAgainstSavings;
use App\Models\PeriodicSpend;
use App\Models\Spend;
use App\Models\User;
use App\Services\Banking\PlaidHttpClient;
use App\Services\Banking\PlaidLiabilities;
use App\Services\Banking\PlaidSync;
use App\Services\Currency\ExchangeRateProvider;
use App\Services\Currency\FrankfurterExchangeRateProvider;
use ChkltLabs\LaravelPlaid\Events\AccessEnded;
use ChkltLabs\LaravelPlaid\Events\ApplyingSync;
use ChkltLabs\LaravelPlaid\Events\SyncCompleted;
use ChkltLabs\LaravelPlaid\Events\SyncStarting;
use ChkltLabs\LaravelPlaid\LaravelTransport;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Passport;
use Pgvector\Laravel\Schema as PgvectorSchema;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        Passport::ignoreRoutes();

        $this->app->bind(ExchangeRateProvider::class, FrankfurterExchangeRateProvider::class);
        $this->app->singleton(EmbeddingSpec::class, fn () => EmbeddingSpec::fromConfig());

        $this->app->bind(LaravelTransport::class, PlaidHttpClient::class);

        Schema::defaultStringLength(191);

        Relation::enforceMorphMap([
            'user' => User::class,
            'spend' => Spend::class,
            'periodic_spend' => PeriodicSpend::class,
            'loan_against_savings' => LoanAgainstSavings::class,
            'account' => Account::class,
            'card' => Card::class,
        ]);
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        $viewProductionDiagnostics = static fn (User $user): bool => $user->is_admin === true
            && $user->email === 'erik@erikgratz.com';
        Gate::define('authorizePassport', $viewProductionDiagnostics);
        Gate::define('viewPorthole', $viewProductionDiagnostics);
        Gate::define('viewLogs', $viewProductionDiagnostics);

        $scopes = ['profile:read' => 'Read your account profile'];
        if (config('porthole.enabled')) {
            $scopes[Registrar::OAUTH_SCOPE] = 'Read site diagnostics through Porthole';
        }

        Passport::tokensCan($scopes);
        Passport::setDefaultScope(config('porthole.enabled') ? Registrar::OAUTH_SCOPE : 'profile:read');
        Passport::tokensExpireIn(now()->addHour());
        Passport::refreshTokensExpireIn(now()->addDays(30));
        Passport::personalAccessTokensExpireIn(now()->addDays(30));
        Passport::authorizationView('auth.authorize');

        Event::listen(SyncStarting::class, [PlaidSync::class, 'authorize']);
        Event::listen(ApplyingSync::class, [PlaidSync::class, 'handle']);
        Event::listen(SyncCompleted::class, PlaidLiabilities::class);
        Event::listen(AccessEnded::class, [PlaidSync::class, 'stop']);

        PgvectorSchema::register();
        $this->loadMigrationsFrom(database_path('migrations/pgsql'));
        PgsqlMigrationHooks::register();
    }
}
