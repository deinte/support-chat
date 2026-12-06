<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Availability;

use Deinte\SupportChat\Contracts\Availability;
use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Enums\AvailabilityStatus;
use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Exceptions\SlackException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Online when any of `availability.slack_user_ids` is active in Slack (needs
 * the users:read bot scope).
 *
 * Away in Slack is not the same as unreachable: a new chat still notifies their
 * phone and they are often back within minutes. So while everyone listed is
 * away, the opening hours decide: inside them (or without any hours) it is
 * Reachable, outside them Away. Falls back to the schedule on any API error.
 */
final class SlackPresenceAvailability implements Availability
{
    public function __construct(
        private readonly SlackClient $slack,
        private readonly ScheduleAvailability $schedule,
    ) {}

    public function status(): AvailabilityStatus
    {
        $userIds = array_values(array_filter((array) config('support-chat.availability.slack_user_ids', []), is_string(...)));

        if ($userIds === []) {
            return $this->schedule->status();
        }

        $key = 'support-chat:presence:'.sha1(implode(',', $userIds));
        $cached = Cache::get($key);

        if (is_string($cached) && ($status = AvailabilityStatus::tryFrom($cached))) {
            return $status;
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

    /** Everyone listed is away in Slack: reachable inside the opening hours, else away. */
    protected function whileAway(): AvailabilityStatus
    {
        return $this->schedule->status() === AvailabilityStatus::Away
            ? AvailabilityStatus::Away
            : AvailabilityStatus::Reachable;
    }
}
