<?php

use App\Http\Controllers\BenchController;
use Illuminate\Support\Facades\Route;

Route::controller(BenchController::class)->group(function () {
    Route::get('/', 'index')->name('bench');
    Route::post('/projects', 'project');
    Route::post('/messages', 'message')->middleware('throttle:30,1');
    Route::post('/messages/{id}/confirm', 'confirm');
    Route::get('/messages/{id}/files/{index}', 'download')->whereNumber(['id', 'index']);
    Route::patch('/tasks/{id}', 'change');
    Route::post('/tasks/{id}/undo', 'undo');
    Route::post('/sync', 'sync')->middleware('throttle:6,1');
});
