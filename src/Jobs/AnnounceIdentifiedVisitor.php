<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Jobs;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Slack\ThreadFormatter;
use Deinte\SupportChat\SupportChat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Tells the Slack thread who an anonymous visitor turned out to be once they
 * signed in. Queued: it runs from the widget's poll, which must not wait on
 * Slack. Best effort, like every notice in the thread.
 */
final class AnnounceIdentifiedVisitor implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $conversationId)
    {
        $this->onQueue(SupportChat::queue());
    }

    public function handle(SlackClient $slack, ThreadFormatter $formatter): void
    {
        $conversation = Conversation::query()->find($this->conversationId);

        if ($conversation?->slack_thread_ts === null || $conversation->slack_channel === null) {
            return;
        }

        $message = $formatter->identified($conversation);

        try {
            $slack->postMessage($conversation->slack_channel, $message['text'], $message['blocks'], $conversation->slack_thread_ts);
        } catch (SlackException $exception) {
            Log::info('Support chat: could not announce the signed-in visitor in Slack', [
                'error' => $exception->error,
                'conversation' => $conversation->public_id,
            ]);
        }
    }
}
