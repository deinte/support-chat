<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Data;

/** A visitor's emailed reply, as parsed by an InboundEmailDriver. */
final readonly class InboundEmail
{
    public function __construct(
        /** The conversation's public_id, taken from the Reply-To address. */
        public string $conversationId,
        public string $fromEmail,
        /** The reply text without the quoted history. */
        public string $body,
    ) {}
}
