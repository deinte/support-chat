<?php

declare(strict_types=1);

use Deinte\SupportChat\Http\Controllers\AssetController;
use Deinte\SupportChat\Http\Controllers\AvatarController;
use Deinte\SupportChat\Http\Controllers\BootController;
use Deinte\SupportChat\Http\Controllers\ContinueController;
use Deinte\SupportChat\Http\Controllers\ConversationController;
use Deinte\SupportChat\Http\Controllers\EmailController;
use Deinte\SupportChat\Http\Controllers\MessageController;
use Deinte\SupportChat\Http\Controllers\ProactiveController;
use Deinte\SupportChat\Http\Controllers\ReadController;
use Deinte\SupportChat\Http\Middleware\EnsureSupportChatActive;
use Illuminate\Support\Facades\Route;

Route::middleware([...(array) config('support-chat.routes.middleware', ['web']), EnsureSupportChatActive::class])
    ->group(function (): void {
        Route::get('boot', BootController::class)->name('boot');
        Route::get('conversation', ConversationController::class)->name('conversation');
        Route::post('messages', MessageController::class)->name('messages.store');
        Route::post('read', ReadController::class)->name('read');
        Route::post('email', EmailController::class)->name('email');
        Route::post('proactive', ProactiveController::class)->name('proactive');
        Route::get('continue/{conversation}', ContinueController::class)->name('continue');
    });

// Without the web group: no session cookie on a response that is cached for a year.
Route::middleware(EnsureSupportChatActive::class)
    ->get('assets/{file}', AssetController::class)
    ->name('asset');

// Fetched by Slack for the visitor's icon; cached for a year as well.
Route::middleware(EnsureSupportChatActive::class)
    ->get('avatars/{initials}/{color}.png', AvatarController::class)
    ->name('avatar');
