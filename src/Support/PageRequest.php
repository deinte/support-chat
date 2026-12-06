<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * The page a deferred widget reports it is on, as a request of its own: same
 * host as the widget's call (a URL on another host is reduced to its path),
 * matched against the app's routes so route-name patterns work. A URL that
 * matches no route still matches path patterns.
 */
final class PageRequest
{
    public static function from(Request $request, mixed $url): Request
    {
        $parts = is_string($url) ? parse_url($url) : false;

        if (! is_array($parts)) {
            return $request;
        }

        $path = '/'.ltrim((string) ($parts['path'] ?? '/'), '/');
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        $page = Request::create($request->getSchemeAndHttpHost().$path.$query);

        try {
            $route = app(Router::class)->getRoutes()->match($page);
            $page->setRouteResolver(fn () => $route);
        } catch (HttpExceptionInterface) {
            // No route: only path patterns can match.
        }

        return $page;
    }
}
