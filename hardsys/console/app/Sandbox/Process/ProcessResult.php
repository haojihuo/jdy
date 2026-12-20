<?php

namespace App\Sandbox\Process;

final class ProcessResult
{
    public function __construct(
        public readonly int $exitCode,
        public readonly string $stdout,
        public readonly string $stderr,
        public readonly bool $timedOut = false,
    ) {}

    public function ok(): bool
    {
        return $this->exitCode === 0 && ! $this->timedOut;
    }

    public function out(): string
    {
        return trim($this->stdout);
    }

    public function err(): string
    {
        return trim($this->stderr);
    }
}
