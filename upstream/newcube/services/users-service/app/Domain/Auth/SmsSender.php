<?php

namespace App\Domain\Auth;

interface SmsSender
{
    /**
     * @throws \RuntimeException
     */
    public function send(string $mobile, string $scene, string $code): void;
}
