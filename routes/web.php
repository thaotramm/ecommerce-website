<?php

use App\Http\Controllers\ShopController;
use Illuminate\Support\Facades\Route;

Route::any('/', [ShopController::class, 'index'])->name('home');
Route::any('/{file}.php', [ShopController::class, 'legacy'])->where('file', '[A-Za-z0-9_-]+');

Route::get('/use', fn () => redirect('/use/index.php'));
Route::get('/use/', fn () => redirect('/use/index.php'));
Route::any('/use/{file}.php', [ShopController::class, 'legacySeller'])->where('file', '[A-Za-z0-9_-]+');

Route::get('/uploads/{path}', [ShopController::class, 'customerUpload'])->where('path', '.*');
Route::get('/use/uploads/{path}', [ShopController::class, 'sellerUpload'])->where('path', '.*');
