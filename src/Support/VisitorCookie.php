<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Support;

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
}
