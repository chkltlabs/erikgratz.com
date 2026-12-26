<?php

use App\Http\Controllers\LocationSearchController;
use App\Services\Security\SecurityMonitor;
use Chkltlabs\Decoy\Signal;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::get('/', fn () => redirect('/home'));

Volt::route('/security', 'page.security')->name('security');
Route::get('/.well-known/security.txt', function () {
    $email = config('contact.email');
    $expires = config('security.expires');
    $canonical = secure_url(route('security.txt', [], false));
    $policy = secure_url(route('security', [], false));

    return response("Contact: mailto:$email\nExpires: {$expires}T00:00:00Z\nCanonical: $canonical\nPolicy: $policy\n", 200, ['Content-Type' => 'text/plain; charset=utf-8']);
})->name('security.txt');

Route::get('/archive/status', function (SecurityMonitor $monitor) {
    abort_unless(SecurityMonitor::enabled('public'), 404);
    $monitor->metric('public', 'traffic');
    $monitor->report(new Signal('archive', 'resource', 'public'));

    return response('Archive unavailable.', 200, [
        'Content-Type' => 'text/plain', 'Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow',
    ]);
})->middleware('throttle:decoy-archive')->name('decoy.archive');

Volt::route('/home', 'page.home')->name('home');
Volt::route('/work', 'page.work')->name('work');
Volt::route('/experience', 'page.experience')->name('experience');
Volt::route('/fit', 'page.fit')->middleware('throttle:20,1')->name('fit');
Volt::route('/photo', 'page.photo')->name('photo');
Volt::route('/contact', 'page.contact')->name('contact');
Volt::route('/portfolio', 'page.portfolio')->name('portfolio');
Volt::route('/portfolio/{project}', 'page.portfolio')->name('portfolio.show');
Volt::route('/play', 'page.play')->name('play');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', fn () => redirect()->route('filament.admin.pages.dashboard'))->name('dashboard');
    Route::get('/admin/location-search', LocationSearchController::class)
        ->middleware('throttle:30,1')
        ->name('admin.location-search');
});

require __DIR__.'/auth.php';
