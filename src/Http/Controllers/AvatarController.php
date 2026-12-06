<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Avatars\InitialsAvatar;
use Illuminate\Http\Response;

/**
 * Serves a visitor's initials picture for Slack to show next to their
 * messages. The URL holds only the initials and a colour, never a name.
 */
final class AvatarController
{
    public function __invoke(string $initials, string $color): Response
    {
        $initials = rawurldecode($initials);

        abort_unless(ctype_digit($color) && InitialsAvatar::isValid($initials, (int) $color), 404);
        abort_unless(InitialsAvatar::canRender(), 404);

        return response(InitialsAvatar::render($initials, (int) $color), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
