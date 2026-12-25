<?php

use Illuminate\Support\Facades\Route;
use Support\Language;
use Support\PersonController;
use Support\TeamController;

// /api/client/extensions/support: whoever is signed in. PersonController starts from the requests of this person, TeamController from the team's list.
Route::controller(PersonController::class)->middleware(Language::class)->group(function (): void {
    Route::get('/', 'start');
    Route::get('/words/{language}', 'words')->where('language', '[A-Za-z_-]{2,12}');
    Route::get('/export', 'export')->middleware('throttle:6,10,support-export');
    Route::put('/mail', 'mail');
    Route::post('/facts', 'facts')->middleware('throttle:20,1,support-facts');
    Route::get('/help', 'help')->middleware('throttle:60,1,support-help');
    Route::get('/help/{article}', 'article')->whereNumber('article');
    Route::post('/help/{article}/helped', 'helped')->whereNumber('article')->middleware('throttle:20,10,support-helped');
    Route::get('/files/{file}', 'file')->whereUuid('file');
    Route::get('/requests', 'index');
    Route::post('/requests', 'store');
    Route::whereUuid('request')->prefix('/requests/{request}')->group(function (): void {
        Route::get('/', 'show');
        Route::delete('/', 'delete');
        Route::get('/now', 'now');
        Route::post('/seen', 'seen');
        Route::post('/writing', 'writing');
        Route::post('/messages', 'write');
        Route::post('/facts', 'addFacts');
        Route::post('/solve', 'solve');
        Route::post('/open', 'open');
        Route::put('/rating', 'rate');
        Route::post('/access', 'giveAccess');
        Route::delete('/access', 'takeAccess');
        Route::get('/people', 'guests');
        Route::put('/people', 'saveGuests');
    });
});

Route::controller(TeamController::class)->middleware(Language::class)->prefix('/team')->group(function (): void {
    Route::get('/count', 'count');
    Route::get('/numbers', 'numbers');
    Route::get('/tools', 'tools');
    Route::post('/replies', 'saveReply');
    Route::put('/replies/{reply}', 'saveReply')->whereNumber('reply');
    Route::delete('/replies/{reply}', 'deleteReply')->whereNumber('reply');
    Route::post('/views', 'saveView');
    Route::delete('/views/{view}', 'deleteView')->whereNumber('view');
    Route::delete('/tags/{tag}', 'deleteTag')->whereNumber('tag');
    Route::get('/requests', 'index');
    Route::post('/many', 'many');
    Route::whereUuid('request')->prefix('/requests/{request}')->group(function (): void {
        Route::get('/', 'show');
        Route::delete('/', 'delete');
        Route::get('/now', 'now');
        Route::post('/seen', 'seen');
        Route::post('/writing', 'writing');
        Route::post('/messages', 'write');
        Route::post('/here', 'here');
        Route::delete('/here', 'left');
        Route::get('/about', 'about');
        Route::get('/others', 'others');
        Route::post('/merge', 'merge');
        Route::get('/server', 'server');
        Route::get('/folder', 'folder');
        Route::get('/file', 'look');
    });
});
