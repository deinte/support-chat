<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Inbound;

use Deinte\SupportChat\Contracts\InboundEmailDriver;
use Deinte\SupportChat\Data\InboundEmail;
use Illuminate\Http\Request;

/** Inbound email replies are off: the webhook answers 404. */
final class NullInboundEmailDriver implements InboundEmailDriver
{
    public function parse(Request $request): ?InboundEmail
    {
        return null;
    }
}
