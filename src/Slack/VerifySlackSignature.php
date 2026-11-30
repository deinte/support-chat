<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * https://api.slack.com/authentication/verifying-requests-from-slack
 *
 * HMAC-SHA256 over `v0:{timestamp}:{raw body}`, constant-time compared;
 * timestamps more than five minutes away are refused. 403 with an empty body.
 */
final class VerifySlackSignature
{
    public const TOLERANCE_SECONDS = 300;

    public function handle(Request $request, Closure $next): Response
    {
        $secret = (string) config('support-chat.slack.signing_secret');
        $timestamp = (string) $request->header('X-Slack-Request-Timestamp', '');
        $signature = (string) $request->header('X-Slack-Signature', '');

        if ($secret === '' || $signature === '' || ! ctype_digit($timestamp)) {
            return response('', 403);
        }

        if (abs(now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return response('', 403);
        }

        $expected = 'v0='.hash_hmac('sha256', "v0:{$timestamp}:".$request->getContent(), $secret);

        if (! hash_equals($expected, $signature)) {
            return response('', 403);
        }

        return $next($request);
    }
}
