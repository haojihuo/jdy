<?php

namespace App\Domain\Companies;

use RuntimeException;

final class UsersAuthException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        string $message,
    ) {
        parent::__construct($message);
    }

    public static function unauthenticated(): self
    {
        return new self(401, "\u{672A}\u{767B}\u{5F55}\u{6216}\u{4EE4}\u{724C}\u{65E0}\u{6548}");
    }

    public static function unavailable(): self
    {
        return new self(503, "\u{4F01}\u{4E1A}\u{8303}\u{56F4}\u{6682}\u{65F6}\u{65E0}\u{6CD5}\u{786E}\u{8BA4}\u{FF0C}\u{8BF7}\u{7A0D}\u{540E}\u{91CD}\u{8BD5}");
    }
}
