<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Support;

use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\SupportChat;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * `limits.per_minute` and `limits.per_hour` per visitor (user id, else visitor
 * token, else IP), plus twice those per IP.
 */
final class MessageRateLimiter
{
    /** Seconds until the visitor may send again, or null when allowed. */
    public function retryAfter(Request $request, VisitorContext $context): ?int
    {
        foreach ($this->limits($request, $context) as [$key, $max]) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return max(1, RateLimiter::availableIn($key));
            }
        }

        return null;
    }

    /**
     * Count a delivered message. $token is the conversation's visitor token, so an
     * anonymous visitor's first message (sent before they had a cookie) counts
     * against the same key as the ones that follow.
     */
    public function hit(Request $request, VisitorContext $context, ?string $token = null): void
    {
        foreach ($this->limits($request, $context, $token) as [$key, , $decay]) {
            RateLimiter::hit($key, $decay);
        }
    }

    /** @return array<int, array{0: string, 1: int, 2: int}> */
    private function limits(Request $request, VisitorContext $context, ?string $token = null): array
    {
        $perMinute = max(1, (int) config('support-chat.limits.per_minute', 6));
        $perHour = max(1, (int) config('support-chat.limits.per_hour', 40));

        $token ??= $request->cookie(SupportChat::COOKIE);
        $visitor = match (true) {
            $context->userId !== null => 'user:'.$context->userId,
            is_string($token) && $token !== '' => 'token:'.$token,
            default => 'ip:'.$request->ip(),
        };
        $visitor = sha1($visitor);
        $ip = sha1((string) $request->ip());

        return [
            ["support-chat:visitor-minute:{$visitor}", $perMinute, 60],
            ["support-chat:visitor-hour:{$visitor}", $perHour, 3600],
            ["support-chat:ip-minute:{$ip}", $perMinute * 2, 60],
            ["support-chat:ip-hour:{$ip}", $perHour * 2, 3600],
        ];
    }
}
