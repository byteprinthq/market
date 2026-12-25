<?php

use Illuminate\Support\Facades\Route;
use Market\PictureController;

Route::get('/picture', PictureController::class)->middleware('throttle:900,1,market-pictures');
Route::post('/pictures', [PictureController::class, 'many'])->middleware('throttle:120,1,market-pages-pictures');
