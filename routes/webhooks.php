<?php

declare(strict_types=1);

use Deinte\SupportChat\Http\Controllers\InboundEmailController;
use Deinte\SupportChat\Http\Controllers\SlackEventsController;
use Deinte\SupportChat\Http\Middleware\EnsureSupportChatActive;
use Deinte\SupportChat\Slack\VerifySlackSignature;
use Illuminate\Support\Facades\Route;

Route::middleware([
    EnsureSupportChatActive::class,
    'throttle:'.(int) config('support-chat.routes.webhook_per_minute', 600).',1',
])->group(function (): void {
    Route::post('slack/events', SlackEventsController::class)
        ->middleware(VerifySlackSignature::class)
        ->name('slack.events');

    Route::post('inbound/email', InboundEmailController::class)->name('inbound.email');
});
