<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

final class PageMatcher
{
    /**
     * True when the request's route name matches one of $routes (Str::is) or
     * its path matches one of $paths (Request::is). With neither given, every
     * page matches.
     *
     * @param  array<int, string>  $routes
     * @param  array<int, string>  $paths
     */
    public static function matches(Request $request, array $routes, array $paths): bool
    {
        if ($routes === [] && $paths === []) {
            return true;
        }

        $name = $request->route()?->getName();

        if ($name !== null && $routes !== [] && Str::is($routes, $name)) {
            return true;
        }

        return $paths !== [] && $request->is(...$paths);
    }
}
