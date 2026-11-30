<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Mail;

use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\SupportChat;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Collection;

final class StaffReplyMail extends Mailable
{
    /** @param  Collection<int, Message>  $messages */
    public function __construct(
        public readonly Conversation $conversation,
        public readonly Collection $messages,
        public readonly string $continueUrl,
    ) {
        $locale = $conversation->context['locale'] ?? null;

        if (is_string($locale) && $locale !== '') {
            $this->locale($locale);
        }
    }

    public function envelope(): Envelope
    {
        $replyTo = config('support-chat.fallback.reply_to');

        return new Envelope(
            subject: SupportChat::text('mail_subject', ['name' => $this->agentName()]),
            replyTo: is_string($replyTo) && $replyTo !== ''
                ? [new Address(str_replace('{conversation}', $this->conversation->public_id, $replyTo))]
                : [],
        );
    }

    public function content(): Content
    {
        return new Content(
            html: 'support-chat::mail.reply',
            text: 'support-chat::mail.reply-text',
            with: [
                'agentName' => $this->agentName(),
                'visitorName' => $this->conversation->name,
            ],
        );
    }

    private function agentName(): string
    {
        $name = config('support-chat.agent.name');

        return is_string($name) && $name !== '' ? $name : (string) config('app.name');
    }
}
