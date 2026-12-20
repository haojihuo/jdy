<?php

namespace Tests\Feature\Proto;

use App\Sandbox\Process\ProcessResult;
use App\Sandbox\Process\ProcessRunner;

/**
 * 假 pnpm：vue-tsc 可按次数失败（报错里点名文件），vite build 直接写 dist/index.html。
 */
final class FakeBuildRunner implements ProcessRunner
{
    /** @var list<array{argv: list<string>, env: array<string, string>, timeout: int}> */
    public array $calls = [];

    public int $failTypecheckTimes = 0;

    public string $typecheckError = "src/pages/Hazards.vue:12:5 - error TS2322: Type 'string' is not assignable to type 'number'.";

    public function run(array $argv, ?string $stdin = null, int $timeoutSeconds = 120, array $env = []): ProcessResult
    {
        $this->calls[] = ['argv' => $argv, 'env' => $env, 'timeout' => $timeoutSeconds];
        $web = $argv[2] ?? '';
        if (in_array('vue-tsc', $argv, true)) {
            if ($this->failTypecheckTimes > 0) {
                $this->failTypecheckTimes--;

                return new ProcessResult(2, $web.'/'.$this->typecheckError."\nFound 1 error.", '');
            }

            return new ProcessResult(0, '', '');
        }
        if (in_array('vite', $argv, true)) {
            $i = array_search('--outDir', $argv, true);
            $dist = $i !== false ? $argv[$i + 1] : $web.'/../dist';
            @mkdir($dist.'/assets', 0775, true);
            file_put_contents($dist.'/index.html', '<!doctype html><div id="app"></div><script type="module" src="./assets/index.js"></script>');
            file_put_contents($dist.'/assets/index.js', 'console.log(1)');

            return new ProcessResult(0, 'built', '');
        }

        return new ProcessResult(0, '', '');
    }

    public function count(string $tool): int
    {
        return count(array_filter($this->calls, fn (array $c): bool => in_array($tool, $c['argv'], true)));
    }
}
