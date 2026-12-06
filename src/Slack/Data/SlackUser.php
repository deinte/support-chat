<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Data;

/**
 * What the support chat needs from a users.info `user` object: a name to show
 * with a staff reply and a profile picture. The picture is only kept as an
 * https URL, since it is rendered on the visitor's page.
 */
final readonly class SlackUser
{
    public function __construct(
        public string $id,
        public ?string $firstName = null,
        public ?string $realName = null,
        public ?string $avatar = null,
    ) {}

    /** @param  array<string, mixed>  $user */
    public static function fromArray(array $user): self
    {
        $profile = is_array($user['profile'] ?? null) ? $user['profile'] : [];

        return new self(
            id: is_string($user['id'] ?? null) ? $user['id'] : '',
            firstName: self::text($profile['first_name'] ?? null),
            realName: self::text($profile['real_name'] ?? null) ?? self::text($user['real_name'] ?? null),
            avatar: self::httpsUrl($profile['image_72'] ?? null) ?? self::httpsUrl($profile['image_48'] ?? null),
        );
    }

    /** The first name, else the full name. */
    public function name(): ?string
    {
        return $this->firstName ?? $this->realName;
    }

    protected static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    protected static function httpsUrl(mixed $value): ?string
    {
        $value = self::text($value);

        return $value !== null && str_starts_with($value, 'https://') ? $value : null;
    }
}
