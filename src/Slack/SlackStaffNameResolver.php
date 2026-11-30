<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Contracts\StaffNameResolver;
use Deinte\SupportChat\Exceptions\SlackException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Names from `slack.staff_names` first, then Slack's users.info (needs the
 * users:read bot scope): the profile's first name, else the real name.
 * Answers are cached; when Slack refuses or is unreachable there is no name.
 */
final class SlackStaffNameResolver implements StaffNameResolver
{
    /** A refusal is remembered briefly, so each reply does not wait on Slack again. */
    private const FAILURE_CACHE_SECONDS = 300;

    public function __construct(private readonly SlackClient $slack) {}

    public function name(string $slackUserId): ?string
    {
        $configured = config("support-chat.slack.staff_names.{$slackUserId}");

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $key = 'support-chat:staff-name:'.$slackUserId;
        $cached = Cache::get($key);

        if (is_string($cached)) {
            return $cached === '' ? null : $cached;
        }

        try {
            $user = $this->slack->userInfo($slackUserId);
        } catch (SlackException $exception) {
            Log::warning('Support chat: Slack user lookup failed', ['error' => $exception->error, 'user' => $slackUserId]);
            Cache::put($key, '', self::FAILURE_CACHE_SECONDS);

            return null;
        }

        $name = $this->pick($user['profile']['first_name'] ?? null)
            ?? $this->pick($user['profile']['real_name'] ?? null)
            ?? $this->pick($user['real_name'] ?? null);

        Cache::put($key, $name ?? '', max(1, (int) config('support-chat.slack.staff_name_cache_seconds', 86400)));

        return $name;
    }

    private function pick(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
