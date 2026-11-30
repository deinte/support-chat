<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Data;

final readonly class SlackMessageRef
{
    public function __construct(
        public string $channel,
        public string $ts,
    ) {}
}
