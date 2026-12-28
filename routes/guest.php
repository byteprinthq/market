<?php

use Illuminate\Support\Facades\Route;
use Market\MergedController;

// For the games of the players, who have no account here. The address cannot be guessed and names nothing but this one file.
Route::get('/merged/{uuid}.zip', MergedController::class)->whereUuid('uuid')->withoutMiddleware('web')->middleware('throttle:120,1,market-merged');
