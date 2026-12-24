<?php

use Illuminate\Support\Facades\Route;
use Support\Language;
use Support\ServerController;

// /api/client/servers/{server}/extensions/support
Route::get('/', ServerController::class)->middleware(Language::class);
