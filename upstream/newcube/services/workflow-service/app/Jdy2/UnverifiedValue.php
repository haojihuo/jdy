<?php

namespace App\Jdy2;

/** 服务端核对不了的公式值：条件碰到它就停，别处读到当作空 */
final class UnverifiedValue implements \Stringable, \JsonSerializable
{
    public function __toString(): string
    {
        return '';
    }

    public function jsonSerialize(): mixed
    {
        return null;
    }
}
