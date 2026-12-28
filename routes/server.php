<?php

use Illuminate\Support\Facades\Route;
use Market\AddonController;
use Market\BrowseController;
use Market\CrossplayController;
use Market\ManageController;
use Market\MergedController;

// /api/client/servers/{server}/extensions/market. The panel lets every person of a server through: each action checks its own rights (Guard).
Route::get('/here', [BrowseController::class, 'here']);
Route::get('/', [BrowseController::class, 'start']);
Route::get('/games', [BrowseController::class, 'games']);
Route::put('/setup', [BrowseController::class, 'choose']);
Route::get('/filters', [BrowseController::class, 'filters']);
Route::get('/search', [BrowseController::class, 'search']);
Route::get('/project', [BrowseController::class, 'project']);
Route::get('/versions', [BrowseController::class, 'versions']);
Route::get('/worlds', [BrowseController::class, 'worlds']);
Route::get('/inside', [BrowseController::class, 'inside']);
Route::get('/version', [BrowseController::class, 'version']);

Route::get('/installed', [ManageController::class, 'installed']);
Route::post('/identify', [ManageController::class, 'identify']);
Route::get('/updates', [ManageController::class, 'updates']);
Route::post('/plan', [ManageController::class, 'plan']);
Route::post('/install', [ManageController::class, 'install']);
Route::post('/remove', [ManageController::class, 'remove']);
Route::post('/switch', [ManageController::class, 'switch']);

Route::post('/packs', [ManageController::class, 'readPack']);
Route::get('/packs/{change}', [ManageController::class, 'planPack'])->whereUuid('change');
Route::get('/pack', [ManageController::class, 'planOut']);
Route::post('/pack/out', [ManageController::class, 'out']);
Route::post('/packs/{change}', [ManageController::class, 'startPack'])->whereUuid('change');
Route::delete('/packs/{change}', [ManageController::class, 'dropPack'])->whereUuid('change');

Route::get('/merged', [MergedController::class, 'show']);
Route::post('/merged', [MergedController::class, 'make']);

Route::get('/kept', [ManageController::class, 'kept']);
Route::delete('/kept', [ManageController::class, 'deleteKept']);

Route::get('/crossplay', [CrossplayController::class, 'show']);
Route::post('/crossplay', [CrossplayController::class, 'set']);
Route::post('/crossplay/off', [CrossplayController::class, 'off']);
Route::post('/crossplay/check', [CrossplayController::class, 'check'])->middleware('throttle:20,1,market-crossplay');

Route::get('/addons', [AddonController::class, 'show']);
Route::post('/addons/upload', [AddonController::class, 'upload'])->middleware('throttle:20,1,market-addons');
Route::post('/addons', [AddonController::class, 'read']);
Route::put('/addons', [AddonController::class, 'set']);
Route::post('/addons/remove', [AddonController::class, 'remove']);
Route::post('/addons/{change}', [AddonController::class, 'start'])->whereUuid('change');

Route::get('/changes', [BrowseController::class, 'changes']);
Route::get('/changes/{change}', [BrowseController::class, 'change'])->whereUuid('change');
Route::post('/changes/{change}/undo', [ManageController::class, 'undo'])->whereUuid('change');
Route::post('/changes/{change}/cancel', [ManageController::class, 'cancel'])->whereUuid('change');
Route::post('/changes/{change}/on', [ManageController::class, 'goOn'])->whereUuid('change');
