<?php

namespace App\Site\Publish;

final class GuardResult
{
    /** @param  list<string>  $reasons */
    private function __construct(public readonly string $decision, public readonly array $reasons = []) {}

    public static function allow(): self
    {
        return new self('allow');
    }

    /** @param  list<string>  $reasons */
    public static function review(array $reasons): self
    {
        return new self('review', array_values($reasons));
    }

    /** @param  list<string>  $reasons */
    public static function reject(array $reasons): self
    {
        return new self('reject', array_values($reasons));
    }
}
