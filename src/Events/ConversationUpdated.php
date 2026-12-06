<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A nudge with an empty payload on the public channel `support-chat.{public_id}`:
 * the widget fetches through its own cookie-protected endpoint when it hears it.
 * Sent at once instead of queued: it already runs in a queued job or a staff
 * action, and a second queue hop is the delay websockets are meant to remove.
 */
final class ConversationUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public readonly string $conversationId) {}

    public function broadcastOn(): Channel
    {
        return new Channel(config('support-chat.broadcast.channel_prefix', 'support-chat.').$this->conversationId);
    }

    public function broadcastAs(): string
    {
        return 'conversation.updated';
    }

    /** @return array<string, never> */
    public function broadcastWith(): array
    {
        return [];
    }
}
