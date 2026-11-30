<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\SupportChat;
use Illuminate\Http\Response;

/**
 * Serves widget.{hash}.js and widget.{hash}.css. The current hash is cached
 * for a year; an outdated hash (a page rendered before a deploy) still gets
 * the current file, but uncached, so no stale copy is pinned.
 */
final class AssetController
{
    private const TYPES = ['js' => 'text/javascript; charset=utf-8', 'css' => 'text/css; charset=utf-8'];

    public function __invoke(string $file): Response
    {
        abort_unless((bool) preg_match('/^widget\.([a-f0-9]{8,64})\.(js|css)$/', $file, $match), 404);

        [, $hash, $type] = $match;
        $current = SupportChat::assetHash($type);

        abort_if($current === null, 404);

        return response((string) file_get_contents(SupportChat::assetPath($type)), 200, [
            'Content-Type' => self::TYPES[$type],
            'Cache-Control' => $hash === $current ? 'public, max-age=31536000, immutable' : 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
