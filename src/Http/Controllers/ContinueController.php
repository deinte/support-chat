<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Support\VisitorCookie;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The signed link from the fallback mail. Valid: sets the visitor cookie and
 * opens the widget on `continue.redirect_to`. Expired, tampered or unknown:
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
            return response()->view('support-chat::continue-expired', [], 403);
        }

        $target = (string) config('support-chat.continue.redirect_to', '/');
        $target .= (str_contains($target, '?') ? '&' : '?').'support-chat=open';

        return redirect()->to($target)->withCookie(VisitorCookie::for($model));
    }
}
