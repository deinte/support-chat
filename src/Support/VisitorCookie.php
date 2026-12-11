<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Support;

use Deinte\SupportChat\Actions\ResolveConversation;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * HttpOnly, SameSite=Lax, lives `retention.days`. The host's EncryptCookies
 * middleware (web group) encrypts it.
 */
final class VisitorCookie
{
    public static function for(Conversation $conversation): Cookie
    {
        return cookie(
            SupportChat::COOKIE,
            $conversation->visitor_token,
            max(1, (int) config('support-chat.retention.days', 365)) * 24 * 60,
            '/',
            null,
            null,
            true,
            false,
            'lax',
        );
    }

    /**
     * Remembers which conversation the mailed link opened, for as long as such a
     * link stays valid. The signed link proves access to that chat's mailbox, so
     * it reopens even a chat that belongs to an account the browser is not
     * signed in to ({@see ResolveConversation}).
     */
    public static function continued(Conversation $conversation): Cookie
    {
        return cookie(
            SupportChat::CONTINUE_COOKIE,
            $conversation->public_id,
            max(1, (int) config('support-chat.continue.link_days', 7)) * 24 * 60,
            '/',
            null,
            null,
            true,
            false,
            'lax',
        );
    }
}
