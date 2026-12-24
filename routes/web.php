<?php

use Illuminate\Support\Facades\Route;
use Market\PictureController;

Route::get('/picture', PictureController::class)->middleware('throttle:900,1,market-pictures');
