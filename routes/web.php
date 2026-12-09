<?php

use App\Http\Middleware\EnsureChurchChosen;
use App\Livewire\Auth\ChangePassword;
use App\Livewire\Auth\ChooseChurch;
use App\Livewire\Auth\ForgotPassword;
use App\Livewire\Auth\Login;
use App\Livewire\Auth\SetPassword;
use App\Livewire\Home;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', Login::class)->name('login');
    Route::get('/password/forgot', ForgotPassword::class)->name('password.forgot');
    Route::get('/password/set/{token}', SetPassword::class)->name('password.set');
});

Route::middleware('auth')->group(function () {
    Route::get('/church', ChooseChurch::class)->name('church.choose');
    Route::get('/password/change', ChangePassword::class)->name('password.change');

    Route::post('/logout', function (Request $request) {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    })->name('logout');

    // The staff frame. Every staff screen from Phase 1 on is added in this group.
    Route::middleware(EnsureChurchChosen::class)->group(function () {
        Route::get('/', Home::class)->name('home');
    });
});
