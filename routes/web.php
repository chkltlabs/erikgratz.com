<?php

use App\Http\Controllers\LocationSearchController;
use Illuminate\Support\Facades\Route;
use Livewire\Volt\Volt;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

Route::get('/', fn () => redirect('/home'));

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
