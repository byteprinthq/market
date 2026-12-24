<?php

use Illuminate\Support\Facades\Route;
use Market\BrowseController;
use Market\ManageController;

// /api/client/servers/{server}/extensions/market. The panel lets every person of a server through: each action checks its own rights (Guard).
Route::get('/here', [BrowseController::class, 'here']);
Route::get('/', [BrowseController::class, 'start']);
Route::get('/games', [BrowseController::class, 'games']);
Route::put('/setup', [BrowseController::class, 'choose']);
Route::get('/filters', [BrowseController::class, 'filters']);
Route::get('/search', [BrowseController::class, 'search']);
Route::get('/project', [BrowseController::class, 'project']);
Route::get('/versions', [BrowseController::class, 'versions']);
Route::get('/version', [BrowseController::class, 'version']);

Route::get('/installed', [ManageController::class, 'installed']);
Route::post('/identify', [ManageController::class, 'identify']);
Route::get('/updates', [ManageController::class, 'updates']);
Route::post('/plan', [ManageController::class, 'plan']);
Route::post('/install', [ManageController::class, 'install']);
Route::post('/remove', [ManageController::class, 'remove']);
Route::post('/switch', [ManageController::class, 'switch']);

Route::post('/packs', [ManageController::class, 'readPack']);
Route::post('/packs/{change}', [ManageController::class, 'startPack'])->whereUuid('change');
Route::delete('/packs/{change}', [ManageController::class, 'dropPack'])->whereUuid('change');

Route::get('/changes', [BrowseController::class, 'changes']);
Route::get('/changes/{change}', [BrowseController::class, 'change'])->whereUuid('change');
Route::post('/changes/{change}/undo', [ManageController::class, 'undo'])->whereUuid('change');
Route::post('/changes/{change}/on', [ManageController::class, 'goOn'])->whereUuid('change');
