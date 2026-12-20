<?php

namespace Tests\Feature\Pipeline;

use App\Sandbox\Process\ProcessResult;
use App\Sandbox\Process\ProcessRunner;

/**
 * 假本机命令：php -l / pint 通过（可按次失败）、vue-tsc 可按次失败、vite 写 public/index.html、phpunit 可按次失败、
 * git 记账并返回假 commit、cp -al 真拷贝（vendor 很小）。
 */
final class FakePipelineRunner implements ProcessRunner
{
    /** @var list<array{argv: list<string>, env: array<string, string>}> */
    public array $calls = [];

    public int $failTscTimes = 0;

    public string $tscError = "src/pages/Hazards.vue:12:5 - error TS2322: Type 'string' is not assignable to type 'number'.";

    public int $failPhpunitTimes = 0;

    public string $phpunitError = "There was 1 failure:\n\n1) Tests\\Biz\\HazardFlowTest::test_ok\nFailed asserting that false is true.\n\napp/Http/Controllers/Biz/HazardsController.php:12\n\nFAILURES!\nTests: 3, Assertions: 5, Failures: 1.";

    public int $failPhpLintTimes = 0;

    public int $commits = 0;

    public function run(array $argv, ?string $stdin = null, int $timeoutSeconds = 120, array $env = []): ProcessResult
    {
        $this->calls[] = ['argv' => $argv, 'env' => $env];
        $bin = basename(str_replace('\\', '/', (string) ($argv[0] ?? '')));
        if ($bin === 'cp') {
            // cp -al from to
            $from = $argv[count($argv) - 2];
            $to = $argv[count($argv) - 1];
            $this->copy($from, $to);

            return new ProcessResult(0, '', '');
        }
        if ($bin === 'git') {
            // git -C root -c k=v … <sub> …：第一个既不是选项、也不是 -C / -c 的值的参数就是子命令
            $sub = '';
            foreach ($argv as $i => $a) {
                if ($i === 0 || str_starts_with($a, '-') || in_array($argv[$i - 1], ['-C', '-c'], true)) {
                    continue;
                }
                $sub = $a;
                break;
            }
            if ($sub === 'commit') {
                $this->commits++;
            }
            if ($sub === 'rev-parse') {
                return new ProcessResult(0, str_pad(dechex($this->commits), 40, 'a', STR_PAD_LEFT), '');
            }

            return new ProcessResult(0, '', '');
        }
        if (in_array('-l', $argv, true) && str_contains($bin, 'php')) {
            if ($this->failPhpLintTimes > 0) {
                $this->failPhpLintTimes--;

                return new ProcessResult(255, 'PHP Parse error:  syntax error, unexpected token "}" in '.end($argv).' on line 9', '');
            }

            return new ProcessResult(0, 'No syntax errors detected', '');
        }
        if (array_filter($argv, fn (string $a): bool => str_ends_with($a, 'pint'))) {
            return new ProcessResult(0, 'PASS', '');
        }
        if (in_array('vue-tsc', $argv, true)) {
            if ($this->failTscTimes > 0) {
                $this->failTscTimes--;

                return new ProcessResult(2, $this->tscError."\nFound 1 error.", '');
            }

            return new ProcessResult(0, '', '');
        }
        if (in_array('vite', $argv, true)) {
            $web = $argv[array_search('-C', $argv, true) + 1];
            $public = dirname($web).'/public';
            @mkdir($public.'/assets', 0775, true);
            file_put_contents($public.'/index.html', '<!doctype html><div id="app"></div>');
            file_put_contents($public.'/assets/index.js', 'console.log(1)');

            return new ProcessResult(0, 'built', '');
        }
        if (array_filter($argv, fn (string $a): bool => str_ends_with($a, 'phpunit'))) {
            if ($this->failPhpunitTimes > 0) {
                $this->failPhpunitTimes--;

                return new ProcessResult(1, $this->phpunitError, '');
            }

            return new ProcessResult(0, 'OK (5 tests, 12 assertions)', '');
        }

        return new ProcessResult(0, '', '');
    }

    public function count(string $tool): int
    {
        return count(array_filter($this->calls, fn (array $c): bool => (bool) array_filter($c['argv'], fn (string $a): bool => $a === $tool || str_ends_with($a, '/'.$tool) || str_ends_with($a, '\\'.$tool))));
    }

    private function copy(string $from, string $to): void
    {
        @mkdir($to, 0775, true);
        foreach (scandir($from) ?: [] as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            if (is_dir("{$from}/{$e}")) {
                $this->copy("{$from}/{$e}", "{$to}/{$e}");
            } else {
                copy("{$from}/{$e}", "{$to}/{$e}");
            }
        }
    }
}
