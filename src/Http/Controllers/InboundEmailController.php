<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Contracts\InboundEmailDriver;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Inbound\HandleInboundEmail;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * 404 when the driver does not recognise the request (always, with the null
 * driver); 204 once handled or deliberately ignored; 502 when Slack is down,
 * so the mail provider retries.
 */
final class InboundEmailController
{
    public function __invoke(Request $request, InboundEmailDriver $driver, HandleInboundEmail $handle): Response
    {
        $email = $driver->parse($request);

        abort_if($email === null, 404);

        try {
            $handle->execute($email);
        } catch (SlackException) {
            return response('', 502);
        }

        return response()->noContent();
    }
}
