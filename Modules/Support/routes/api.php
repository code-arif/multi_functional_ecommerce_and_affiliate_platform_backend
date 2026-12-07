<?php

use Illuminate\Support\Facades\Route;
use Modules\Support\Http\Controllers\ChatController;
use Modules\Support\Http\Controllers\TicketController;
use Modules\Support\Http\Controllers\CannedResponseController;
use Modules\Support\Http\Controllers\FaqController;
use Modules\Support\Http\Controllers\CustomerDisputeController;


// ─── Public FAQ Routes ────────────────────────────────────────

Route::prefix('support')->middleware('throttle:api')->group(function () {
    Route::get('faqs',              [FaqController::class, 'publicFaqs']);
    Route::get('faq-categories',    [FaqController::class, 'publicCategories']);
});

// ─── Customer Routes (Authenticated) ──────────────────────────

Route::middleware(['auth:sanctum'])->prefix('support')->group(function () {

    // Tickets
    Route::get('tickets',                   [TicketController::class, 'index']);
    Route::post('tickets',                  [TicketController::class, 'store']);
    Route::get('tickets/{ticket}',           [TicketController::class, 'show']);
    Route::post('tickets/{ticket}/messages', [TicketController::class, 'addMessage']);

    // Disputes (customer-facing)
    Route::get('disputes',                   [CustomerDisputeController::class, 'index']);
    Route::post('disputes',                  [CustomerDisputeController::class, 'store']);
    Route::get('disputes/{dispute}',         [CustomerDisputeController::class, 'show']);

    // Chat
    Route::get('chat/room',                  [ChatController::class, 'myRoom']);
    Route::post('chat/room',                 [ChatController::class, 'createRoom'])->middleware('throttle:10,1');
    Route::get('chat/room/{room}/messages',   [ChatController::class, 'messages']);
    Route::post('chat/room/{room}/messages',  [ChatController::class, 'sendMessage'])->middleware('throttle:30,1');
});

// ─── Admin Routes ─────────────────────────────────────────────

Route::middleware(['auth:sanctum', 'admin'])->prefix('admin/support')->group(function () {

    // Ticket management
    Route::get('tickets',                        [TicketController::class, 'index'])->middleware('permission:chat.view');
    Route::get('tickets/{ticket}',               [TicketController::class, 'show'])->middleware('permission:chat.view');
    Route::post('tickets/{ticket}/messages',     [TicketController::class, 'addMessage'])->middleware('permission:chat.manage');
            Route::patch('tickets/{ticket}/status',      [TicketController::class, 'updateStatus'])->middleware('permission:chat.manage');

        // Support ops (P5): routing, priority and canned replies
        Route::patch('tickets/{ticket}/assign',      [TicketController::class, 'assign'])->middleware('permission:chat.manage');
        Route::patch('tickets/{ticket}/priority',    [TicketController::class, 'updatePriority'])->middleware('permission:chat.manage');

        Route::get('canned-responses',               [CannedResponseController::class, 'index'])->middleware('permission:chat.view');
        Route::post('canned-responses',              [CannedResponseController::class, 'store'])->middleware('permission:chat.manage');
        Route::put('canned-responses/{cannedResponse}', [CannedResponseController::class, 'update'])->middleware('permission:chat.manage');
        Route::delete('canned-responses/{cannedResponse}', [CannedResponseController::class, 'destroy'])->middleware('permission:chat.manage');

    // FAQ management
    Route::get('faqs',                           [FaqController::class, 'index'])->middleware('permission:chat.view');
    Route::post('faqs',                          [FaqController::class, 'store'])->middleware('permission:chat.manage');
    Route::get('faqs/{faq}',                     [FaqController::class, 'show'])->middleware('permission:chat.view');
    Route::put('faqs/{faq}',                     [FaqController::class, 'update'])->middleware('permission:chat.manage');
    Route::delete('faqs/{faq}',                  [FaqController::class, 'destroy'])->middleware('permission:chat.manage');

    // FAQ Categories management
    Route::get('faq-categories',                 [FaqController::class, 'categories'])->middleware('permission:chat.view');
    Route::post('faq-categories',                [FaqController::class, 'storeCategory'])->middleware('permission:chat.manage');
    Route::put('faq-categories/{faqCategory}',   [FaqController::class, 'updateCategory'])->middleware('permission:chat.manage');
    Route::delete('faq-categories/{faqCategory}', [FaqController::class, 'destroyCategory'])->middleware('permission:chat.manage');

    // Chat management
    Route::get('chat/rooms',                     [ChatController::class, 'adminRooms'])->middleware('permission:chat.view');
    Route::get('chat/rooms/{room}/messages',     [ChatController::class, 'messages'])->middleware('permission:chat.view');
    Route::post('chat/rooms/{room}/messages',    [ChatController::class, 'sendMessage'])->middleware('permission:chat.manage');
    Route::post('chat/rooms/{room}/close',       [ChatController::class, 'closeRoom'])->middleware('permission:chat.manage');
});
