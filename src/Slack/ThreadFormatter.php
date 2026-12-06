<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;

/**
 * Builds Slack messages. Visitor text goes out as `plain_text` (no formatting,
 * no mentions) and Slack-escaped in the `text` notification fallback. The
 * staff context carries no secrets and no IP address.
 */
final class ThreadFormatter
{
    /** @return array{text: string, blocks: array<int, array<string, mixed>>} */
    public function starter(Conversation $conversation, string $body): array
    {
        $who = $this->who($conversation);
        $context = (array) $conversation->context;

        $details = [];

        if (filled($context['page_url'] ?? null)) {
            $details[] = '*'.Mrkdwn::escape(SupportChat::text('slack_page')).':* '.Mrkdwn::escape((string) $context['page_url']);
        }

        foreach ((array) ($context['facts'] ?? []) as $label => $value) {
            $details[] = '*'.Mrkdwn::escape((string) $label).':* '.Mrkdwn::escape((string) $value);
        }

        if (filled($context['user_agent'] ?? null)) {
            $details[] = '*'.Mrkdwn::escape(SupportChat::text('slack_device')).':* '.Mrkdwn::escape((string) $context['user_agent']);
        }

        if (filled($context['admin_url'] ?? null)) {
            $details[] = '<'.Mrkdwn::escape((string) $context['admin_url']).'|'.Mrkdwn::escape(SupportChat::text('slack_admin_link')).'>';
        }

        $blocks = [
            ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $who]],
        ];

        if ($details !== []) {
            $blocks[] = ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => implode("\n", $details)]]];
        }

        $blocks[] = $this->messageBlock($body);

        return [
            'text' => strip_tags($who).': '.Mrkdwn::escape($body),
            'blocks' => $blocks,
        ];
    }

    /** @return array{text: string, blocks: array<int, array<string, mixed>>} */
    public function reply(string $body): array
    {
        return [
            'text' => Mrkdwn::escape($body),
            'blocks' => [$this->messageBlock($body)],
        ];
    }

    /**
     * A staff reply written outside Slack, posted by the bot: who wrote it,
     * then the text as plain text.
     *
     * @return array{text: string, blocks: array<int, array<string, mixed>>}
     */
    public function staffReply(string $authorName, string $body): array
    {
        $label = SupportChat::text('slack_staff_reply', ['name' => $authorName]);

        return [
            'text' => Mrkdwn::escape($label).' '.Mrkdwn::escape($body),
            'blocks' => [
                ['type' => 'context', 'elements' => [['type' => 'plain_text', 'text' => $label, 'emoji' => true]]],
                $this->messageBlock($body),
            ],
        ];
    }

    /**
     * The visitor signed in after starting the chat: who they turned out to be,
     * with the facts and admin link staff would have seen in a starter.
     *
     * @return array{text: string, blocks: array<int, array<string, mixed>>}
     */
    public function identified(Conversation $conversation): array
    {
        $who = $this->who($conversation);
        $context = (array) $conversation->context;
        $headline = Mrkdwn::escape(SupportChat::text('slack_identified')).' '.$who;

        $details = [];

        foreach ((array) ($context['facts'] ?? []) as $label => $value) {
            $details[] = '*'.Mrkdwn::escape((string) $label).':* '.Mrkdwn::escape((string) $value);
        }

        if (filled($context['admin_url'] ?? null)) {
            $details[] = '<'.Mrkdwn::escape((string) $context['admin_url']).'|'.Mrkdwn::escape(SupportChat::text('slack_admin_link')).'>';
        }

        $blocks = [['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => $headline]]];

        if ($details !== []) {
            $blocks[] = ['type' => 'context', 'elements' => [['type' => 'mrkdwn', 'text' => implode("\n", $details)]]];
        }

        return ['text' => strip_tags($headline), 'blocks' => $blocks];
    }

    /** @return array{text: string, blocks: array<int, array<string, mixed>>} */
    public function notice(string $text): array
    {
        return [
            'text' => Mrkdwn::escape($text),
            'blocks' => [['type' => 'context', 'elements' => [['type' => 'plain_text', 'text' => $text, 'emoji' => true]]]],
        ];
    }

    private function who(Conversation $conversation): string
    {
        $short = substr($conversation->public_id, 0, 8);

        $parts = array_filter([
            filled($conversation->name) ? '*'.Mrkdwn::escape((string) $conversation->name).'*' : null,
            filled($conversation->email) ? Mrkdwn::escape((string) $conversation->email) : null,
        ]);

        if ($parts === []) {
            $parts[] = '*'.Mrkdwn::escape(SupportChat::text('slack_anonymous')).'*';
        }

        return implode(' · ', $parts).' · `'.$short.'`';
    }

    /** @return array<string, mixed> */
    private function messageBlock(string $body): array
    {
        return ['type' => 'section', 'text' => ['type' => 'plain_text', 'text' => $body, 'emoji' => false]];
    }
}
