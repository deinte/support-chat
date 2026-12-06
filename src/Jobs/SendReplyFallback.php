<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Jobs;

use Deinte\SupportChat\Contracts\ReplyNotifier;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Enums\ReplyReceipt;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\SupportChat;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

/**
 * Mails the staff messages the visitor has not read and that were not mailed
 * yet, all in one go, with a signed link back into the chat. Nothing to send
 * (read in the widget) or no usable address: does nothing.
 *
 * Mails as soon as the visitor is gone (no widget heartbeat within
 * `live.presence_seconds`). While they are still on the site it checks again a
 * little later, and mails anyway once the oldest unread reply is older than
 * `fallback.live_unread_seconds`. One pending check per conversation: it mails
 * every unread reply, so later replies do not need their own.
 */
final class SendReplyFallback implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    /** Longer than any delay the job is queued with. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $conversationId)
    {
        $this->onQueue(SupportChat::queue());
    }

    public function uniqueId(): string
    {
        return (string) $this->conversationId;
    }

    public function handle(ReplyNotifier $notifier): void
    {
        // Several queued fallbacks for one conversation must not mail the same messages twice.
        Cache::lock("support-chat:fallback:{$this->conversationId}", 120)
            ->block(30, fn () => $this->send($notifier));
    }

    private function send(ReplyNotifier $notifier): void
    {
        $conversation = Conversation::query()->find($this->conversationId);

        if ($conversation === null || ! $conversation->hasUsableEmail()) {
            return;
        }

        $messages = $conversation->messages()
            ->where('author', MessageAuthor::Staff->value)
            ->whereNull('notified_at')
            ->when($conversation->visitor_last_read_at, fn (Builder $q, $readAt) => $q->where('created_at', '>', $readAt))
            ->orderBy('id')
            ->get();

        if ($messages->isEmpty()) {
            return;
        }

        if ($this->visitorIsAround($conversation, $messages->first())) {
            // The sync driver ignores delays: checking again would loop at once.
            if ($this->job?->getConnectionName() !== 'sync') {
                self::dispatch($conversation->id)->delay(self::presenceSeconds());
            }

            return;
        }

        if ($this->stillLive($conversation)) {
            return;
        }

        $continueUrl = $this->continueUrl($conversation);

        $notifier->notify($conversation, $messages, $continueUrl);

        $conversation->messages()->whereKey($messages->modelKeys())->update(['notified_at' => now()]);

        MarkRepliesInSlack::dispatchFor($conversation, $messages->modelKeys(), ReplyReceipt::Mailed);
    }

    /**
     * Seconds without a widget heartbeat after which the visitor counts as gone.
     */
    public static function presenceSeconds(): int
    {
        return max(1, (int) config('support-chat.live.presence_seconds', 45));
    }

    /**
     * The widget is still open on their screen and the oldest unread reply has not
     * waited `live_unread_seconds` yet: give them the chance to read it there.
     */
    private function visitorIsAround(Conversation $conversation, Message $oldestUnread): bool
    {
        $limit = config('support-chat.fallback.live_unread_seconds', 600);

        return $this->present($conversation)
            && ($limit === null || $oldestUnread->created_at->diffInSeconds(now()) < (int) $limit);
    }

    /** `live_unread_seconds` null: replies are never mailed while the visitor is around. */
    private function stillLive(Conversation $conversation): bool
    {
        return config('support-chat.fallback.live_unread_seconds', 600) === null && $this->present($conversation);
    }

    private function present(Conversation $conversation): bool
    {
        return $conversation->last_seen_at !== null
            && $conversation->last_seen_at->diffInSeconds(now()) <= self::presenceSeconds();
    }

    /**
     * Signed for the host the conversation started on: a queued job has no
     * request, so without it every link would point at the app URL.
     */
    private function continueUrl(Conversation $conversation): string
    {
        $origin = $conversation->context['origin'] ?? null;
        $origin = is_string($origin) && preg_match('#^https?://[^/\s]+$#', $origin) ? $origin : null;

        if ($origin !== null) {
            URL::forceRootUrl($origin);
        }

        try {
            return URL::temporarySignedRoute(
                'support-chat.continue',
                now()->addDays(max(1, (int) config('support-chat.continue.link_days', 7))),
                ['conversation' => $conversation->public_id],
            );
        } finally {
            if ($origin !== null) {
                URL::forceRootUrl(null);
            }
        }
    }
}
