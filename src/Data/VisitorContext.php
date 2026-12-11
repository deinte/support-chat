<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Data;

/**
 * Who the visitor is and what staff should know. `facts` and `adminUrl` go to
 * Slack only and never reach the browser.
 */
final readonly class VisitorContext
{
    /**
     * @param  array<string, string>  $facts  ordered label => value pairs shown to staff
     */
    public function __construct(
        public ?string $userId = null,
        public ?string $name = null,
        public ?string $email = null,
        public array $facts = [],
        public ?string $adminUrl = null,
        /** The visitor's profile picture; shown on their messages in Slack when it is an https URL. */
        public ?string $avatarUrl = null,
    ) {}

    public function identified(): bool
    {
        return $this->userId !== null;
    }
}
