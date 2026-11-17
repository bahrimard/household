<?php

use App\Modules\Communication\Http\Controllers\ChatController;
use App\Modules\Communication\Http\Controllers\ChildPolicyController;
use App\Modules\Communication\Http\Controllers\NoteController;
use Illuminate\Support\Facades\Route;

Route::middleware('household')->group(function () {
    // Obrolan (polling JSON: GET /chat/{id}/messages?after=<id pesan terakhir>&since=<server_time>)
    Route::get('/chat', [ChatController::class, 'index'])->name('chat.index');
    Route::post('/chat', [ChatController::class, 'store'])->name('chat.store');
    Route::get('/chat/unread', [ChatController::class, 'unread'])->name('chat.unread');
    Route::get('/chat/policies', [ChildPolicyController::class, 'index'])->name('chat.policies');
    Route::put('/chat/policies/{person}', [ChildPolicyController::class, 'update'])->name('chat.policies.update');
    Route::get('/chat/{conversation}', [ChatController::class, 'show'])->whereUuid('conversation')->name('chat.show');
    Route::get('/chat/{conversation}/messages', [ChatController::class, 'messages'])->whereUuid('conversation')->name('chat.messages');
    Route::post('/chat/{conversation}/messages', [ChatController::class, 'send'])->whereUuid('conversation')->middleware('throttle:60,1')->name('chat.send');
    Route::put('/chat/{conversation}/messages/{message}', [ChatController::class, 'update'])->whereUuid(['conversation', 'message'])->name('chat.update');
    Route::delete('/chat/{conversation}/messages/{message}', [ChatController::class, 'destroy'])->whereUuid(['conversation', 'message'])->name('chat.destroy');
    Route::post('/chat/{conversation}/read', [ChatController::class, 'read'])->whereUuid('conversation')->name('chat.read');
    Route::post('/chat/{conversation}/members', [ChatController::class, 'addMember'])->whereUuid('conversation')->name('chat.members.add');
    Route::post('/chat/{conversation}/leave', [ChatController::class, 'leave'])->whereUuid('conversation')->name('chat.leave');

    // Catatan rahasia (hanya pemilik; berbagi sementara)
    Route::get('/notes', [NoteController::class, 'index'])->name('notes.index');
    Route::get('/notes/create', [NoteController::class, 'create'])->name('notes.create');
    Route::post('/notes', [NoteController::class, 'store'])->name('notes.store');
    Route::get('/notes/{note}', [NoteController::class, 'show'])->whereUuid('note')->name('notes.show');
    Route::get('/notes/{note}/edit', [NoteController::class, 'edit'])->whereUuid('note')->name('notes.edit');
    Route::put('/notes/{note}', [NoteController::class, 'update'])->whereUuid('note')->name('notes.update');
    Route::delete('/notes/{note}', [NoteController::class, 'destroy'])->whereUuid('note')->name('notes.destroy');
    Route::post('/notes/{note}/pin', [NoteController::class, 'pin'])->whereUuid('note')->name('notes.pin');
    Route::post('/notes/{note}/unlock', [NoteController::class, 'unlock'])->whereUuid('note')->middleware('throttle:10,1')->name('notes.unlock');
    Route::post('/notes/{note}/lock', [NoteController::class, 'lock'])->whereUuid('note')->name('notes.lock');
    Route::post('/notes/{note}/shares', [NoteController::class, 'share'])->whereUuid('note')->name('notes.share');
    Route::delete('/notes/{note}/shares/{policy}', [NoteController::class, 'revokeShare'])->whereUuid(['note', 'policy'])->name('notes.share.revoke');
});
