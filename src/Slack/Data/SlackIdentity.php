<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Data;

/**
 * Who a message appears to come from in Slack, instead of the bot: a display
 * name and an icon (an https picture or an emoji). Needs the
 * chat:write.customize bot scope; without it the message is posted as the bot.
 */
final readonly class SlackIdentity
{
    public string $username;

    public function __construct(
        string $username,
        public ?string $iconUrl = null,
        public ?string $iconEmoji = null,
    ) {
        // Slack cuts display names at 80 characters.
        $this->username = mb_substr(trim($username), 0, 80);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return array_filter([
            'username' => $this->username,
            'icon_url' => $this->iconUrl !== null && str_starts_with($this->iconUrl, 'https://') ? $this->iconUrl : null,
            'icon_emoji' => $this->iconEmoji,
        ], fn (?string $value): bool => $value !== null && $value !== '');
    }
}
