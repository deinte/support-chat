<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Contracts;

use Deinte\SupportChat\Data\InboundEmail;
use Illuminate\Http\Request;

interface InboundEmailDriver
{
    /**
     * Verify the provider's webhook and parse it. null means "not a valid
     * inbound mail" and answers 404.
     */
    public function parse(Request $request): ?InboundEmail;
}
