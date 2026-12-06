<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Actions;

use Carbon\CarbonInterface;
use Deinte\SupportChat\Contracts\StaffNameResolver;
use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Enums\ReplyMode;
use Deinte\SupportChat\Jobs\SendReplyFallback;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\SupportChat;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Stores a staff reply with who wrote it, nudges the widget and queues the
 * email fallback. A reply from Slack names its author through the Slack user;
 * a reply written in the host app ({@see SendStaffReply}) passes the name and
 * picture itself. A Slack retry (same `ts`) returns null and changes nothing.
 */
final class ReceiveStaffReply
{
    public function __construct(private readonly StaffNameResolver $names) {}

    public function execute(
        Conversation $conversation,
        string $body,
        ?string $slackTs,
        ?string $slackUserId = null,
        ?string $authorName = null,
        ?string $authorAvatar = null,
    ): ?Message {
        if ($slackTs !== null && $conversation->messages()->where('slack_ts', $slackTs)->exists()) {
            return null;
        }

        try {
            $message = $conversation->messages()->create([
                'author' => MessageAuthor::Staff,
                'body' => $body,
                'slack_ts' => $slackTs,
                'slack_user_id' => $slackUserId,
                // Snapshots: the transcript keeps the name and picture the person had when replying.
                'author_name' => $authorName ?? ($slackUserId !== null ? $this->names->name($slackUserId) : null),
                'author_avatar' => $authorAvatar ?? ($slackUserId !== null ? $this->names->avatar($slackUserId) : null),
            ]);
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        $mode = $this->mode($conversation, now());

        $conversation->update([
            // A reply in a closed thread is still delivered, but never reopens it.
            'status' => $conversation->isClosed() ? ConversationStatus::Closed : ConversationStatus::Waiting,
            'last_staff_message_at' => now(),
        ]);

        SupportChat::nudge($conversation->public_id);

        // A live reply is checked once the visitor would have missed a heartbeat; the
        // job mails it when they are gone and checks again while they are around.
        $delay = $mode === ReplyMode::Live
            ? SendReplyFallback::presenceSeconds()
            : (int) config('support-chat.fallback.delay_seconds', 60);

        SendReplyFallback::dispatch($conversation->id)->delay(max(0, $delay));

        return $message;
    }

    /**
     * Live when the reply comes within the reply window of the visitor's last
     * message and the widget polled within the presence window. Both inclusive.
     */
    public function mode(Conversation $conversation, CarbonInterface $repliedAt): ReplyMode
    {
        $wrote = $conversation->last_visitor_message_at;
        $seen = $conversation->last_seen_at;

        if ($wrote === null || $seen === null) {
            return ReplyMode::Async;
        }

        $at = $repliedAt->getTimestamp();
        $window = (int) config('support-chat.live.reply_window_seconds', 300);
        $presence = (int) config('support-chat.live.presence_seconds', 45);

        return $at - $wrote->getTimestamp() <= $window && $at - $seen->getTimestamp() <= $presence
            ? ReplyMode::Live
            : ReplyMode::Async;
    }
}
