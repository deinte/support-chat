<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Jobs;

use Deinte\SupportChat\Contracts\ReplyNotifier;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;

/**
 * Mails the staff messages the visitor has not read and that were not mailed
 * yet, all in one go, with a signed link back into the chat. Nothing to send
 * (read in the widget) or no usable address: does nothing.
 */
final class SendReplyFallback implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly int $conversationId)
    {
        $this->onQueue(SupportChat::queue());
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

        $continueUrl = URL::temporarySignedRoute(
            'support-chat.continue',
            now()->addDays(max(1, (int) config('support-chat.continue.link_days', 7))),
            ['conversation' => $conversation->public_id],
        );

        $notifier->notify($conversation, $messages, $continueUrl);

        $conversation->messages()->whereKey($messages->modelKeys())->update(['notified_at' => now()]);
    }
}
