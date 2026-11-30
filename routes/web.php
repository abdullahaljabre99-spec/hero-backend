<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/login', function () {
    if (request()->expectsJson() || request()->is('api/*')) {
        return response()->json(['message' => 'Unauthenticated.', 'errors' => null], 401);
    }

    return redirect()->away(config('app.frontend_url', 'http://localhost:5173/login'));
})->name('login');
