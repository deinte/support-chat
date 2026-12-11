<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Jobs;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Puts the presence reaction (`slack.presence`) on the thread's first message
 * while the visitor is on the site and takes it off once they leave or the
 * chat closes, so staff see in the channel who is still around.
 *
 * `presence_marked_at` records that the reaction is on. It flips with a
 * conditional update, so concurrent check-ins queue one job per change.
 * Best effort: a reaction that fails never matters to the visitor.
 */
final class ShowVisitorPresenceInSlack implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $conversationId,
        public readonly bool $online,
    ) {
        $this->onQueue(SupportChat::queue());
    }

    public static function online(Conversation $conversation): void
    {
        if (
            $conversation->presence_marked_at !== null
            || $conversation->slack_thread_ts === null
            || $conversation->isClosed()
            || SupportChat::presenceEmoji() === null
        ) {
            return;
        }

        self::flip($conversation, true);
    }

    public static function offline(Conversation $conversation): void
    {
        if ($conversation->presence_marked_at === null) {
            return;
        }

        self::flip($conversation, false);
    }

    private static function flip(Conversation $conversation, bool $online): void
    {
        $markedAt = $online ? now() : null;

        $changed = Conversation::query()
            ->whereKey($conversation->getKey())
            ->when($online, fn ($query) => $query->whereNull('presence_marked_at'), fn ($query) => $query->whereNotNull('presence_marked_at'))
            ->update(['presence_marked_at' => $markedAt]);

        $conversation->presence_marked_at = $markedAt;
        $conversation->syncOriginalAttribute('presence_marked_at');

        // After commit: a chat starts inside a transaction, and a worker that ran
        // before it committed would find no conversation and drop the mark.
        if ($changed === 1) {
            self::dispatch($conversation->id, $online)->afterCommit();
        }
    }

    public function handle(SlackClient $slack): void
    {
        $emoji = SupportChat::presenceEmoji();
        $conversation = Conversation::query()->find($this->conversationId);

        if ($emoji === null || $conversation?->slack_channel === null || $conversation->slack_thread_ts === null) {
            return;
        }

        try {
            $this->online
                ? $slack->addReaction($conversation->slack_channel, $conversation->slack_thread_ts, $emoji)
                : $slack->removeReaction($conversation->slack_channel, $conversation->slack_thread_ts, $emoji);
        } catch (SlackException $exception) {
            if ($exception->error === 'missing_scope') {
                if (Cache::add('support-chat:slack-no-presence', true, now()->addDay())) {
                    Log::notice('Support chat: add the reactions:write bot scope to show in Slack which visitors are online');
                }

                return;
            }

            Log::info('Support chat: could not show the visitor presence in Slack', [
                'error' => $exception->error,
                'conversation' => $conversation->public_id,
            ]);
        }
    }
}
