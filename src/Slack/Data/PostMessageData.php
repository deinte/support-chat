<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Data;

/** The body of chat.postMessage. Link and media previews are always off. */
final readonly class PostMessageData
{
    /** @param  array<int, array<string, mixed>>  $blocks */
    public function __construct(
        public string $channel,
        public string $text,
        public array $blocks = [],
        public ?string $threadTs = null,
        public ?SlackIdentity $as = null,
    ) {}

    public function withoutIdentity(): self
    {
        return new self($this->channel, $this->text, $this->blocks, $this->threadTs);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return array_filter([
            ...($this->as?->toArray() ?? []),
            'channel' => $this->channel,
            'text' => $this->text,
            'blocks' => $this->blocks,
            'thread_ts' => $this->threadTs,
            'unfurl_links' => false,
            'unfurl_media' => false,
        ], fn (mixed $value): bool => $value !== null && $value !== []);
    }
}
