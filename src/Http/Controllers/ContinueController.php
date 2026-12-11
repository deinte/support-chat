<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Support\VisitorCookie;
use Deinte\SupportChat\SupportChat;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed link from the fallback mail. Valid: sets the visitor cookie (and
 * remembers the link opened this chat) and opens the widget on
 * `continue.redirect_to`. Expired, tampered or unknown:
 * the expired page (403), never a stack trace or a bare 404.
 */
final class ContinueController
{
    public function __invoke(Request $request, string $conversation): RedirectResponse|Response
    {
        $model = $request->hasValidSignature()
            ? Conversation::query()->where('public_id', $conversation)->first()
            : null;

        if ($model === null) {
            return response()->view('support-chat::continue-expired', ['target' => SupportChat::continueTarget()], 403);
        }

        return redirect()->to(SupportChat::continueTarget())
            ->withCookie(VisitorCookie::for($model))
            ->withCookie(VisitorCookie::continued($model));
    }
}
