<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Mail;

use Deinte\SupportChat\Contracts\ReplyNotifier;
use Deinte\SupportChat\Models\Conversation;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/** Sends StaffReplyMail right away: SendReplyFallback already runs on the queue. */
final class MailReplyNotifier implements ReplyNotifier
{
    public function notify(Conversation $conversation, Collection $messages, string $continueUrl): void
    {
        Mail::mailer(config('support-chat.fallback.mailer'))
            ->to(new Address((string) $conversation->email, (string) $conversation->name))
            ->send(new StaffReplyMail($conversation, $messages, $continueUrl));
    }
}
