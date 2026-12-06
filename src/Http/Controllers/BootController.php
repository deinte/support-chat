<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Support\PageRequest;
use Deinte\SupportChat\View\Components\Widget;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The visitor- and page-specific half of a deferred bootstrap: called on load
 * and after every client-side navigation with `?url=` the page's address.
 * Never cached: it carries the CSRF token and the visitor's unread count.
 */
final class BootController
{
    public function __invoke(Request $request, Widget $widget): JsonResponse
    {
        $page = PageRequest::from($request, $request->query('url'));

        return response()
            ->json($widget->visitorPayload($request, $page))
            ->header('Cache-Control', 'no-store, private');
    }
}
