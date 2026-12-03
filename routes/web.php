<?php

use App\Http\Controllers\AttentionController;
use App\Http\Controllers\BenchController;
use App\Http\Controllers\CodexDispatchController;
use App\Http\Controllers\KnowledgeController;
use App\Http\Middleware\LocalCodexDispatch;
use Illuminate\Support\Facades\Route;

Route::get('/desktop/ready', static fn () => response()->noContent()->withHeaders([
    'X-My-Bench' => 'desktop',
    'Cache-Control' => 'no-store',
]));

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

Route::patch('/knowledge/projects/{id}/followups/{key}', [KnowledgeController::class, 'date'])->whereNumber('id')->where('key', '[a-f0-9]{64}');
Route::post('/knowledge/projects/{id}/followups/{key}/arrange', [KnowledgeController::class, 'arrange'])->whereNumber('id')->where('key', '[a-f0-9]{64}');
Route::get('/attention', [AttentionController::class, 'index']);
Route::post('/attention/decide', [AttentionController::class, 'decide']);
Route::patch('/attention/settings', [AttentionController::class, 'settings']);
Route::get('/knowledge/followups/unmatched', [KnowledgeController::class, 'unmatched']);
Route::post('/knowledge/projects/{id}/followups/{key}/relink', [KnowledgeController::class, 'relink'])->whereNumber('id')->where('key', '[a-f0-9]{64}');
Route::get('/knowledge/followups', [KnowledgeController::class, 'followups']);
Route::get('/knowledge/digest', [KnowledgeController::class, 'digest']);
Route::get('/knowledge/projects/{id}', [KnowledgeController::class, 'project'])->whereNumber('id');
Route::post('/knowledge/sync', [KnowledgeController::class, 'sync'])->middleware('throttle:6,1');

Route::get('/codex/dispatches', [CodexDispatchController::class, 'index'])->middleware(LocalCodexDispatch::class);
Route::prefix('tasks/{id}/codex')->middleware(LocalCodexDispatch::class)->whereNumber('id')->controller(CodexDispatchController::class)->group(function () {
    Route::get('/', 'history');
    Route::post('/runs/{run}/open', 'openChat')->whereNumber('run')->middleware('throttle:15,1');
    Route::post('/preview', 'preview')->middleware('throttle:30,1');
    Route::post('/dispatch', 'dispatch')->middleware('throttle:12,1');
});
