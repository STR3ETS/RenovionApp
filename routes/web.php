<?php

use App\Http\Controllers\Auth\ChoosePasswordController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Os\AiController;
use App\Http\Controllers\Os\DemoController;
use App\Http\Controllers\Os\FileController;
use App\Http\Controllers\Os\ShellController;
use App\Http\Controllers\Os\StateController;
use Illuminate\Support\Facades\Route;

/*
| Renovion Groep draait als één pagina (de schermen uit het prototype). De server
| levert inloggen, de gedeelde staat en de bestanden.
*/

Route::middleware('guest')->group(function () {
    Route::get('/inloggen', [LoginController::class, 'create'])->name('login');
    Route::post('/inloggen', [LoginController::class, 'store'])->middleware('throttle:login')->name('login.store');
});

// De link uit een uitnodiging: inloggen zonder wachtwoord en meteen een eigen wachtwoord kiezen
Route::get('/uitnodiging/{user}', [InvitationController::class, 'show'])->whereNumber('user')->middleware('throttle:20,1')->name('invite');

// Oude adressen uit de vorige app
Route::redirect('/login', '/inloggen');
Route::redirect('/dashboard', '/vandaag');

Route::get('/manifest.webmanifest', [ShellController::class, 'manifest'])->name('manifest');

// demo.space: een demo-account werkt in de demo-omgeving (eigen tabellen), elk ander account op het echte systeem
Route::middleware(['auth', 'password.chosen', 'demo.space'])->group(function () {
    Route::post('/uitloggen', [LoginController::class, 'destroy'])->name('logout');

    // De demo-omgeving: openen vanuit je eigen account, van rol wisselen, opnieuw vullen en weer terug
    Route::prefix('demo')->name('demo.')->group(function () {
        Route::post('/openen', [DemoController::class, 'open'])->name('open');
        Route::post('/rol', [DemoController::class, 'role'])->name('role');
        Route::post('/opnieuw', [DemoController::class, 'refill'])->middleware('throttle:6,1')->name('refill');
        Route::post('/wachtwoord', [DemoController::class, 'password'])->middleware('throttle:6,1')->name('password');
        Route::post('/verlaten', [DemoController::class, 'leave'])->name('leave');
    });

    // Na een tijdelijk wachtwoord eerst zelf een eigen wachtwoord kiezen
    Route::get('/wachtwoord-kiezen', [ChoosePasswordController::class, 'create'])->name('password.choose');
    Route::post('/wachtwoord-kiezen', [ChoosePasswordController::class, 'store'])->middleware('throttle:login')->name('password.choose.store');

    // Meekijken met een klant (?meekijken={persoon}): dezelfde schermen, maar met wat de klant krijgt en alleen-lezen
    Route::middleware('meekijken')->group(function () {
        Route::get('/', [ShellController::class, 'show'])->name('home');

        Route::prefix('os')->name('os.')->group(function () {
            Route::get('/staat', [StateController::class, 'show'])->name('state');
            Route::get('/wijzigingen', [StateController::class, 'pull'])->name('pull');
            Route::post('/beurt', [StateController::class, 'lease'])->name('lease');
            Route::post('/opslaan', [StateController::class, 'sync'])->middleware('throttle:os-sync')->name('sync');
            Route::post('/bestanden', [FileController::class, 'store'])->middleware('throttle:os-files')->name('files.store');
            Route::get('/bestanden/{file}', [FileController::class, 'show'])->name('files.show');
            Route::post('/accounts/{person}/wachtwoord', [ShellController::class, 'password'])->name('password');

            // Nova en de agents
            Route::post('/nova', [AiController::class, 'ask'])->middleware('throttle:os-ai')->name('nova');
            Route::post('/nova/foto', [AiController::class, 'scan'])->middleware('throttle:os-ai')->name('ai.scan');
            Route::post('/nova/{proposal}/aanpassen', [AiController::class, 'amend'])->name('nova.amend');
            Route::post('/nova/{proposal}/bevestigen', [AiController::class, 'confirm'])->name('nova.confirm');
            Route::post('/agents/goedkeuringen/{approval}', [AiController::class, 'decide'])->name('agents.decide');
            Route::post('/agents/ronde', [AiController::class, 'round'])->middleware('throttle:os-ai')->name('agents.round');
            Route::post('/werkbon-lezen', [AiController::class, 'readWorkOrder'])->middleware('throttle:os-ai')->name('workorder.read');
            Route::post('/offertetekst', [AiController::class, 'writeOffer'])->middleware('throttle:os-ai')->name('offer.write');
            Route::post('/nova/intake', [AiController::class, 'intake'])->middleware('throttle:os-ai')->name('ai.intake');
            Route::post('/nova/blok', [AiController::class, 'block'])->middleware('throttle:os-ai')->name('ai.block');
            Route::post('/nova/offerte', [AiController::class, 'offer'])->middleware('throttle:os-ai')->name('ai.offer');
            Route::post('/nova/bon', [AiController::class, 'receipt'])->middleware('throttle:os-ai')->name('ai.receipt');
            Route::post('/nova/facturatiebon', [AiController::class, 'slip'])->middleware('throttle:os-ai')->name('ai.slip');
            Route::post('/nova/begroting', [AiController::class, 'budget'])->middleware('throttle:os-ai')->name('ai.budget');
        });

        // Elk scherm heeft een eigen adres (/projecten, /project-pd-2026-0001); de app kiest zelf het scherm.
        Route::get('/{scherm}', [ShellController::class, 'show'])
            ->where('scherm', '[a-z][a-z0-9-]*')
            ->name('screen');
    });
});
