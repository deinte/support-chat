<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Middleware;

use Closure;
use Deinte\SupportChat\SupportChat;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Off or half-configured: every package route answers 404. */
final class EnsureSupportChatActive
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(SupportChat::active(), 404);

        return $next($request);
    }
}
