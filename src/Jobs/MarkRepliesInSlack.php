<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Jobs;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Enums\ReplyReceipt;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Reacts on staff replies in the Slack thread so staff see what reached the
 * visitor: read in the chat, or sent by mail. Best effort: a reaction that
 * fails never matters to the visitor.
 */
final class MarkRepliesInSlack implements ShouldQueue
{
    use Queueable;

    /** @param  array<int, int>  $messageIds */
    public function __construct(
        public readonly int $conversationId,
        public readonly array $messageIds,
        public readonly ReplyReceipt $receipt,
    ) {
        $this->onQueue(SupportChat::queue());
    }

    /** @param  array<int, int>  $messageIds */
    public static function dispatchFor(Conversation $conversation, array $messageIds, ReplyReceipt $receipt): void
    {
        if ($messageIds === [] || $receipt->emoji() === null || $conversation->slack_channel === null) {
            return;
        }

        self::dispatch($conversation->id, array_values($messageIds), $receipt);
    }

    public function handle(SlackClient $slack): void
    {
        $emoji = $this->receipt->emoji();
        $conversation = Conversation::query()->find($this->conversationId);

        if ($emoji === null || $conversation?->slack_channel === null) {
            return;
        }

        $timestamps = $conversation->messages()
            ->whereKey($this->messageIds)
            ->where('author', MessageAuthor::Staff->value)
            ->whereNotNull('slack_ts')
            ->pluck('slack_ts');

        foreach ($timestamps as $ts) {
            try {
                $slack->addReaction($conversation->slack_channel, (string) $ts, $emoji);
            } catch (SlackException $exception) {
                if ($exception->error === 'missing_scope') {
                    if (Cache::add('support-chat:slack-no-reactions', true, now()->addDay())) {
                        Log::notice('Support chat: add the reactions:write bot scope to mark seen and mailed replies in Slack');
                    }

                    return;
                }

                Log::info('Support chat: could not mark a reply in Slack', [
                    'error' => $exception->error,
                    'conversation' => $conversation->public_id,
                ]);
            }
        }
    }
}
