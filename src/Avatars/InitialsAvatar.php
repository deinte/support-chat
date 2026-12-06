<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Avatars;

use RuntimeException;

/**
 * The familiar profile picture with initials on a coloured square, used as the
 * visitor's icon in Slack. Initials come from the name, else from the email's
 * local part; the colour from the same text, so a visitor keeps theirs.
 */
final class InitialsAvatar
{
    public const SIZE = 256;

    /** Background colours, all with enough contrast for white text. */
    public const COLORS = ['3b6e8f', '6a5acd', '2e7d6b', 'b5543c', '8a5a83', '4a6fa5', '7a6a2f', 'b0476a', '2f6f8f', '5b7f3a'];

    /** Up to two initials, uppercase; null when there is nothing to take them from. */
    public static function initials(?string $name, ?string $email = null): ?string
    {
        $source = filled($name) ? (string) $name : (filled($email) ? strstr((string) $email, '@', true) : null);

        if ($source === null || $source === false) {
            return null;
        }

        $words = preg_split('/[^\p{L}\p{N}]+/u', $source, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return null;
        }

        $first = mb_substr($words[0], 0, 1);
        $last = count($words) > 1 ? mb_substr($words[array_key_last($words)], 0, 1) : '';

        return mb_strtoupper($first.$last);
    }

    /** A stable colour for one visitor. */
    public static function color(string $seed): int
    {
        return crc32(mb_strtolower(trim($seed))) % count(self::COLORS);
    }

    public static function isValid(string $initials, int $color): bool
    {
        return (bool) preg_match('/^[\p{Lu}\p{Lt}\p{Lo}\p{N}]{1,2}$/u', $initials)
            && isset(self::COLORS[$color]);
    }

    /** GD with FreeType is needed to draw; without it Slack gets the emoji. */
    public static function canRender(): bool
    {
        return function_exists('imagettftext') && function_exists('imagepng');
    }

    public static function font(): string
    {
        return dirname(__DIR__, 2).'/resources/fonts/inter-medium.ttf';
    }

    /** PNG bytes. */
    public static function render(string $initials, int $color): string
    {
        $image = imagecreatetruecolor(self::SIZE, self::SIZE);

        if ($image === false) {
            throw new RuntimeException('Could not create the avatar image.');
        }

        [$r, $g, $b] = sscanf(self::COLORS[$color], '%02x%02x%02x');
        imagefill($image, 0, 0, (int) imagecolorallocate($image, (int) $r, (int) $g, (int) $b));

        $size = mb_strlen($initials) > 1 ? 80 : 96;
        $box = imagettfbbox($size, 0, self::font(), $initials);

        if ($box !== false) {
            // Centre the drawn glyphs, not the advance box: initials sit optically centred.
            $x = (int) round((self::SIZE - ($box[2] - $box[0])) / 2 - $box[0]);
            $y = (int) round((self::SIZE - ($box[1] - $box[7])) / 2 - $box[7]);
            imagettftext($image, $size, 0, $x, $y, (int) imagecolorallocate($image, 255, 255, 255), self::font(), $initials);
        }

        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
