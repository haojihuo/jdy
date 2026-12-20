<?php

namespace Tests\Feature\Proto;

use App\Sandbox\SandboxRunner;
use App\Sandbox\SandboxSpec;

/**
 * 假 Playwright 容器：create() 时按 plan.json 往 shots 目录写 png + result.json，running() 立刻返回 false。
 */
final class FakeShotRunner implements SandboxRunner
{
    /** @var list<SandboxSpec> */
    public array $created = [];

    /** @var list<string> */
    public array $removed = [];

    /** 哪些文件要装作截图失败 @var list<string> */
    public array $failFiles = [];

    public bool $noResult = false;

    public function name(): string
    {
        return 'fake-shot';
    }

    public function available(): bool
    {
        return true;
    }

    public function create(SandboxSpec $spec): string
    {
        $this->created[] = $spec;
        $shots = null;
        foreach ($spec->volumes as $v) {
            if ($v['container'] === '/shots') {
                $shots = $v['host'];
            }
        }
        if ($shots === null || $this->noResult) {
            return 'fake-id';
        }
        $plan = json_decode((string) file_get_contents($shots.'/plan.json'), true);
        $out = [];
        foreach ((array) ($plan['shots'] ?? []) as $s) {
            $ok = ! in_array($s['file'], $this->failFiles, true);
            if ($ok) {
                file_put_contents($shots.'/'.$s['file'], base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg=='));
            }
            $out[] = ['file' => $s['file'], 'path' => $s['path'], 'role' => $s['role'], 'ok' => $ok, 'title' => '页', 'errors' => $ok ? [] : ['pageerror: TypeError x is undefined']];
        }
        file_put_contents($shots.'/result.json', json_encode(['ok' => $this->failFiles === [], 'shots' => $out, 'error' => null]));

        return 'fake-id';
    }

    public function exists(string $name): bool
    {
        return false;
    }

    public function running(string $name): bool
    {
        return false;
    }

    public function stop(string $name, int $timeoutSeconds = 10): void {}

    public function remove(string $name, bool $force = true): void
    {
        $this->removed[] = $name;
    }

    public function exec(string $name, array $argv, int $timeoutSeconds = 120): array
    {
        return ['exit_code' => 0, 'stdout' => '', 'stderr' => ''];
    }

    public function logs(string $name, int $tail = 200): string
    {
        return '';
    }

    public function stats(string $name): ?array
    {
        return null;
    }

    public function list(): array
    {
        return [];
    }

    public function pullImage(string $image, int $timeoutSeconds = 600): void {}
}
