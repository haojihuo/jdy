<?php

namespace Tests\Unit;

use App\Sandbox\Process\ProcessResult;
use App\Sandbox\Process\ProcessRunner;

/** 记录所有命令，按子命令返回预设结果。 */
final class FakeProcessRunner implements ProcessRunner
{
    /** @var list<array{argv: list<string>, env: array<string,string>, timeout:int}> */
    public array $calls = [];

    /** @var array<string, ProcessResult|callable> 以 argv[1]（podman 子命令）为键 */
    public array $responses = [];

    public function __construct()
    {
        // 默认 `podman info` 报 systemd 管理器（限制生效的前提）
        $this->responses['info'] = new ProcessResult(0, "systemd\n", '');
    }

    public function run(array $argv, ?string $stdin = null, int $timeoutSeconds = 120, array $env = []): ProcessResult
    {
        $this->calls[] = ['argv' => $argv, 'env' => $env, 'timeout' => $timeoutSeconds];
        $sub = $argv[1] ?? '';
        $r = $this->responses[$sub] ?? new ProcessResult(0, '', '');

        return is_callable($r) ? $r($argv) : $r;
    }

    /** @return list<list<string>> */
    public function argvs(string $sub): array
    {
        return array_values(array_map(fn ($c) => $c['argv'], array_filter($this->calls, fn ($c) => ($c['argv'][1] ?? '') === $sub)));
    }
}
