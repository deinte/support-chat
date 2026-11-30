<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Actions;

use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Illuminate\Http\Request;

/**
 * The visitor's current (non-closed) conversation: by user id for identified
 * visitors, else by the visitor cookie. An identified visitor without one
 * claims the anonymous conversation their cookie points to.
 */
final class ResolveConversation
{
    public function execute(Request $request, VisitorContext $context): ?Conversation
    {
        $token = $request->cookie(SupportChat::COOKIE);
        $token = is_string($token) && $token !== '' ? $token : null;

        if (! $context->identified()) {
            return $token === null ? null : Conversation::query()
                ->where('visitor_token', $token)
                ->notClosed()
                ->first();
        }

        $conversation = Conversation::query()
            ->where('user_id', $context->userId)
            ->notClosed()
            ->latest('id')
            ->first();

        if ($conversation !== null || $token === null) {
            return $conversation;
        }

        $anonymous = Conversation::query()
            ->where('visitor_token', $token)
            ->whereNull('user_id')
            ->notClosed()
            ->first();

        $anonymous?->update([
            'user_id' => $context->userId,
            'name' => $context->name ?? $anonymous->name,
            'email' => $context->email ?? $anonymous->email,
        ]);

        return $anonymous;
    }
}
