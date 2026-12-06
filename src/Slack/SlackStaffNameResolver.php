<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Contracts\StaffNameResolver;
use Deinte\SupportChat\Exceptions\SlackException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Names from `slack.staff_names` and pictures from `slack.staff_avatars` first,
 * then Slack's users.info (needs the users:read bot scope): the profile's
 * first name, else the real name, and its 72px profile picture. Answers are
 * cached; when Slack refuses or is unreachable there is no name or picture.
 */
final class SlackStaffNameResolver implements StaffNameResolver
{
    /** A refusal is remembered briefly, so each reply does not wait on Slack again. */
    private const FAILURE_CACHE_SECONDS = 300;

    public function __construct(private readonly SlackClient $slack) {}

    public function name(string $slackUserId): ?string
    {
        return $this->pick(config("support-chat.slack.staff_names.{$slackUserId}"))
            ?? $this->profile($slackUserId)['name'];
    }

    public function avatar(string $slackUserId): ?string
    {
        return $this->pick(config("support-chat.slack.staff_avatars.{$slackUserId}"))
            ?? $this->profile($slackUserId)['avatar'];
    }

    /** @return array{name: string|null, avatar: string|null} */
    private function profile(string $slackUserId): array
    {
        $key = 'support-chat:staff-profile:'.$slackUserId;
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return ['name' => $this->pick($cached['name'] ?? null), 'avatar' => $this->pick($cached['avatar'] ?? null)];
        }

        try {
            $user = $this->slack->userInfo($slackUserId);
        } catch (SlackException $exception) {
            Log::warning('Support chat: Slack user lookup failed', ['error' => $exception->error, 'user' => $slackUserId]);
            Cache::put($key, ['name' => null, 'avatar' => null], self::FAILURE_CACHE_SECONDS);

            return ['name' => null, 'avatar' => null];
        }

        $profile = [
            'name' => $this->pick($user['profile']['first_name'] ?? null)
                ?? $this->pick($user['profile']['real_name'] ?? null)
                ?? $this->pick($user['real_name'] ?? null),
            'avatar' => $this->url($user['profile']['image_72'] ?? null)
                ?? $this->url($user['profile']['image_48'] ?? null),
        ];

        Cache::put($key, $profile, max(1, (int) config('support-chat.slack.staff_name_cache_seconds', 86400)));

        return $profile;
    }

    private function pick(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** Only https URLs reach the widget: the picture is rendered on the visitor's page. */
    private function url(mixed $value): ?string
    {
        $value = $this->pick($value);

        return $value !== null && str_starts_with($value, 'https://') ? $value : null;
    }
}
