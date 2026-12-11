<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

use Deinte\SupportChat\Avatars\InitialsAvatar;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Slack\Data\SlackIdentity;
use Deinte\SupportChat\SupportChat;

/**
 * Builds Slack messages. Visitor text goes out as `plain_text` (no formatting,
 * no mentions) and Slack-escaped in the `text` notification fallback. The
 * staff context carries no secrets and no IP address.
 *
 * Visitor messages and staff replies written outside Slack carry an identity
 * (`as`), so the thread shows who said what instead of the bot's name.
 */
final class ThreadFormatter
{
    /** @return array{text: string, blocks: array<int, array<string, mixed>>, as: SlackIdentity} */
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
            'as' => $this->visitor($conversation),
        ];
    }

    /**
     * A later visitor message. One written through the mailed link without
     * signing in to the account that owns the chat says so above the text.
     *
     * @return array{text: string, blocks: array<int, array<string, mixed>>, as: SlackIdentity}
     */
    public function reply(Conversation $conversation, string $body, bool $viaMailLink = false): array
    {
        $blocks = [$this->messageBlock($body)];

        if ($viaMailLink) {
            array_unshift($blocks, ['type' => 'context', 'elements' => [['type' => 'plain_text', 'text' => SupportChat::text('slack_via_mail_link'), 'emoji' => true]]]);
        }

        return [
            'text' => Mrkdwn::escape($body),
            'blocks' => $blocks,
            'as' => $this->visitor($conversation),
        ];
    }

    /** The visitor as a Slack author: their name (or email), marked as the visitor. */
    public function visitor(Conversation $conversation): SlackIdentity
    {
        $name = filled($conversation->name) ? (string) $conversation->name
            : (filled($conversation->email) ? (string) $conversation->email : SupportChat::text('slack_anonymous'));

        $avatar = $this->visitorAvatar($conversation);

        return new SlackIdentity(
            username: SupportChat::text('slack_visitor_name', ['name' => $name]),
            iconUrl: $avatar,
            iconEmoji: $avatar === null ? (string) config('support-chat.slack.visitor_icon', ':bust_in_silhouette:') : null,
        );
    }

    /**
     * The visitor's own profile picture (from the context provider, https only),
     * else an https URL of their initials picture, or null: anonymous, the
     * initials switched off, no GD, or a URL Slack could not fetch.
     */
    private function visitorAvatar(Conversation $conversation): ?string
    {
        $photo = ((array) $conversation->context)['avatar_url'] ?? null;

        if (is_string($photo) && str_starts_with($photo, 'https://')) {
            return $photo;
        }

        if (! config('support-chat.slack.visitor_avatars', true) || ! InitialsAvatar::canRender()) {
            return null;
        }

        $initials = InitialsAvatar::initials($conversation->name, $conversation->email);

        if ($initials === null) {
            return null;
        }

        $url = route('support-chat.avatar', [
            'initials' => $initials,
            'color' => InitialsAvatar::color((string) ($conversation->email ?: $conversation->name)),
        ]);

        return str_starts_with($url, 'https://') ? $url : null;
    }

    /**
     * A staff reply written outside Slack, posted by the bot: who wrote it,
     * then the text as plain text.
     *
     * @return array{text: string, blocks: array<int, array<string, mixed>>, as: SlackIdentity}
     */
    public function staffReply(string $authorName, string $body, ?string $authorAvatar = null): array
    {
        $label = SupportChat::text('slack_staff_reply', ['name' => $authorName]);

        return [
            'text' => Mrkdwn::escape($label).' '.Mrkdwn::escape($body),
            'blocks' => [
                ['type' => 'context', 'elements' => [['type' => 'plain_text', 'text' => $label, 'emoji' => true]]],
                $this->messageBlock($body),
            ],
            'as' => new SlackIdentity($authorName, iconUrl: $authorAvatar),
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
