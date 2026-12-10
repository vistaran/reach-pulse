<?php

use Illuminate\Support\Facades\Route;

// Route::get('/', function () {
//     return response()->json([
//         'app' => config('app.name'),
//         'status' => 'running',
//     ]);
// });

Route::get('/{any}', function () {
    return response()->file(public_path('index.html'));
})->where('any', '^(?!api).*$');