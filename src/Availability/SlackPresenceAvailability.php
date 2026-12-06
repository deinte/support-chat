<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Availability;

use Deinte\SupportChat\Contracts\Availability;
use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Enums\AvailabilityStatus;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Online when any staff member is active in Slack (needs the users:read bot
 * scope). Who counts as staff is found out by itself: the Slack users who
 * answered a chat in the last `availability.detect_days` days. Listing ids in
 * `availability.slack_user_ids` overrides that. Nobody known yet (no reply so
 * far): the opening hours decide.
 *
 * Away in Slack is not the same as unreachable: a new chat still notifies their
 * phone and they are often back within minutes. So while everyone is away, the
 * opening hours decide: inside them (or without any hours) it is Reachable,
 * outside them Away. Falls back to the schedule on any API error.
 */
final class SlackPresenceAvailability implements Availability
{
    /** Enough to cover a team; the most recent repliers first. */
    private const MAX_DETECTED = 10;

    public function __construct(
        private readonly SlackClient $slack,
        private readonly ScheduleAvailability $schedule,
    ) {}

    public function status(): AvailabilityStatus
    {
        $configured = $this->configuredUserIds();
        $key = 'support-chat:presence:'.($configured === [] ? 'detected' : sha1(implode(',', $configured)));
        $cached = Cache::get($key);

        if (is_string($cached) && ($status = AvailabilityStatus::tryFrom($cached))) {
            return $status;
        }

        $userIds = $configured === [] ? $this->detectedUserIds() : $configured;

        if ($userIds === []) {
            return $this->schedule->status();
        }

        try {
            $active = false;

            foreach ($userIds as $userId) {
                if ($this->slack->presence($userId) === SlackPresence::Active) {
                    $active = true;
                    break;
                }
            }
        } catch (SlackException $exception) {
            Log::warning('Support chat: Slack presence lookup failed', ['error' => $exception->error]);

            return $this->schedule->status();
        }

        $status = $active ? AvailabilityStatus::Online : $this->whileAway();

        Cache::put($key, $status->value, max(1, (int) config('support-chat.availability.cache_seconds', 60)));

        return $status;
    }

    /** @return array<int, string> */
    private function configuredUserIds(): array
    {
        return array_values(array_filter((array) config('support-chat.availability.slack_user_ids', []), fn (mixed $id): bool => is_string($id) && trim($id) !== ''));
    }

    /**
     * The Slack users who answered a chat recently, most recent first. Replies
     * written in the host app carry no Slack user and do not count.
     *
     * @return array<int, string>
     */
    private function detectedUserIds(): array
    {
        $days = max(1, (int) config('support-chat.availability.detect_days', 30));

        return Message::query()
            ->where('author', MessageAuthor::Staff->value)
            ->whereNotNull('slack_user_id')
            ->where('created_at', '>=', now()->subDays($days))
            ->groupBy('slack_user_id')
            ->orderByRaw('max(created_at) desc')
            ->limit(self::MAX_DETECTED)
            ->pluck('slack_user_id')
            ->filter(fn (mixed $id): bool => is_string($id) && $id !== '')
            ->values()
            ->all();
    }

    /** Everyone is away in Slack: reachable inside the opening hours, else away. */
    protected function whileAway(): AvailabilityStatus
    {
        return $this->schedule->status() === AvailabilityStatus::Away
            ? AvailabilityStatus::Away
            : AvailabilityStatus::Reachable;
    }
}
