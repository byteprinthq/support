<?php

use Illuminate\Support\Facades\Route;
use Support\AdminController;
use Support\Language;

// /api/admin/extensions/support: administrators only, the panel sees to it.
Route::controller(AdminController::class)->middleware(Language::class)->group(function (): void {
    Route::get('/', 'start');
    Route::put('/options', 'saveOptions');
    Route::post('/subjects', 'saveSubject');
    Route::put('/subjects/order', 'orderSubjects');
    Route::put('/subjects/{subject}', 'saveSubject')->whereNumber('subject');
    Route::delete('/subjects/{subject}', 'deleteSubject')->whereNumber('subject');
    Route::post('/begin/{set}', 'begin')->where('set', '[a-z]{2,20}');
    Route::post('/articles', 'saveArticle');
    Route::put('/articles/order', 'orderArticles');
    Route::put('/articles/{article}', 'saveArticle')->whereNumber('article');
    Route::delete('/articles/{article}', 'deleteArticle')->whereNumber('article');
    Route::get('/people', 'people');
    Route::put('/members/{person}', 'saveMember')->whereNumber('person');
    Route::delete('/members/{person}', 'deleteMember')->whereNumber('person');
    Route::post('/people/{person}/export', 'export')->whereNumber('person');
    Route::delete('/people/{person}', 'forget')->whereNumber('person');
});
