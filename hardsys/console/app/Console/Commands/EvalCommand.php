<?php

namespace App\Console\Commands;

use App\Evals\CaseScorer;
use App\Llm\ChatRequest;
use App\Llm\LlmGateway;
use App\Models\HsModelEval;
use App\Pm\Research\ContentCleaner;
use Illuminate\Console\Command;
use Throwable;

/**
 * hs:eval {suite} —— 跑 evals/<suite>/cases.json，对每个候选模型逐例打分，写 hs_model_evals，打印汇总。
 *   --model=a,b   只测这些模型（默认：用例文件 stage 的全部候选）
 *   --case=id     只跑一个用例
 *   --pass=0.8    通过线
 */
class EvalCommand extends Command
{
    protected $signature = 'hs:eval {suite} {--model=} {--case=} {--pass=0.8} {--purpose=pipeline}';

    protected $description = '模型评测：按用例集给候选模型打分并入库';

    public function handle(LlmGateway $gateway, CaseScorer $scorer): int
    {
        $suite = (string) $this->argument('suite');
        $file = rtrim((string) config('hardsys.evals_path', base_path('../evals')), '/')."/{$suite}/cases.json";
        if (! is_file($file)) {
            $this->error("找不到用例文件：{$file}");

            return self::FAILURE;
        }
        $def = json_decode((string) file_get_contents($file), true);
        if (! is_array($def) || empty($def['cases'])) {
            $this->error('用例文件格式不对（需要 {stage, cases[]}）');

            return self::FAILURE;
        }
        $stage = (string) ($def['stage'] ?? 'quick');
        $registry = $gateway->registry();
        $models = $this->option('model')
            ? array_map('trim', explode(',', (string) $this->option('model')))
            : $registry->candidates($stage, 'primary');
        if (isset($def['stage']) && ($registry->stage($stage)['reviewer'] ?? null) && ! $this->option('model')) {
            $models = array_values(array_unique(array_merge($models, [(string) $registry->stage($stage)['reviewer']])));
        }
        $defaults = (array) ($def['defaults'] ?? []);   // 套件级默认（system / json / max_tokens / effort），用例可覆盖
        $cases = array_values(array_filter((array) $def['cases'], fn ($c) => ! $this->option('case') || ($c['id'] ?? '') === $this->option('case')));
        $cases = array_map(fn (array $c): array => $c + $defaults, $cases);
        // system_ref：system prompt 直接取生产代码里的那份（如 App\Proto\ProtoGenerator::pageSystem），评测与线上不会漂移
        $cases = array_map(function (array $c): array {
            if (! isset($c['system']) && isset($c['system_ref']) && is_callable($c['system_ref'])) {
                $c['system'] = (string) call_user_func($c['system_ref']);
            }

            return $c;
        }, $cases);
        $pass = (float) $this->option('pass');
        $batch = now()->format('ymdHis').'-'.substr(bin2hex(random_bytes(2)), 0, 4);

        $this->line("suite={$suite} stage={$stage} batch={$batch} models=".implode(',', $models).' cases='.count($cases));
        $summary = [];
        foreach ($models as $model) {
            $scores = [];
            $failures = 0;
            $totalMs = 0;
            $tokens = 0;
            foreach ($cases as $case) {
                $id = (string) ($case['id'] ?? 'case');
                // 用例可带 source（研究用的「外部文本」），自动以不可信块附在 prompt 后，评分时用它核引用
                $prompt = (string) $case['prompt'];
                if (! empty($case['source'])) {
                    $prompt .= "\n\n".ContentCleaner::wrap((string) $case['source'], (string) ($case['source_url'] ?? 'eval://source'), (string) ($case['source_title'] ?? ''));
                }
                $req = ChatRequest::prompt($prompt, $case['system'] ?? null)
                    ->with([
                        'jsonMode' => (bool) ($case['json'] ?? false),
                        'maxTokens' => isset($case['max_tokens']) ? (int) $case['max_tokens'] : null,
                        'thinking' => $case['thinking'] ?? null,
                        'effort' => $case['effort'] ?? null,
                    ]);
                $t0 = hrtime(true);
                try {
                    $resp = $gateway->chatWith($model, $req, ['purpose' => (string) $this->option('purpose'), 'stage' => "eval:{$suite}"]);
                    $s = $scorer->score((array) ($case['expect'] ?? []), $resp, $case);
                    $ms = $resp->durationMs;
                    $tokens += $resp->totalTokens();
                    $scores[] = $s['score'];
                    $this->record($suite, $id, $stage, $model, $s['score'], $s['score'] >= $pass, $s['metrics'] + ['tokens' => $resp->totalTokens()], $resp->content, null, $ms, $batch);
                    $this->line(sprintf('  %-28s %-14s %.3f %5dms  %s', $model, $id, $s['score'], $ms, json_encode($s['metrics'], JSON_UNESCAPED_UNICODE)));
                } catch (Throwable $e) {
                    $failures++;
                    $ms = (int) ((hrtime(true) - $t0) / 1e6);
                    $scores[] = 0.0;
                    $this->record($suite, $id, $stage, $model, 0.0, false, [], null, mb_substr($e->getMessage(), 0, 500), $ms, $batch);
                    $this->line(sprintf('  %-28s %-14s ERROR %s', $model, $id, mb_substr($e->getMessage(), 0, 80)));
                }
                $totalMs += $ms;
            }
            $avg = $scores ? array_sum($scores) / count($scores) : 0.0;
            $summary[] = [$model, sprintf('%.3f', $avg), count($scores) - $failures.'/'.count($scores), $totalMs.'ms', $tokens];
        }
        usort($summary, fn ($a, $b) => (float) $b[1] <=> (float) $a[1]);
        $this->table(['model', 'avg score', 'ok/total', 'time', 'tokens'], $summary);

        return self::SUCCESS;
    }

    private function record(string $suite, string $caseId, string $stage, string $model, float $score, bool $passed, array $metrics, ?string $output, ?string $error, int $ms, string $batch): void
    {
        try {
            HsModelEval::query()->create([
                'suite' => $suite, 'case_id' => $caseId, 'stage' => $stage, 'model' => $model,
                'score' => $score, 'passed' => $passed, 'metrics' => $metrics,
                'output' => $output !== null ? mb_substr($output, 0, 20000) : null,
                'error' => $error, 'duration_ms' => $ms, 'batch' => $batch,
            ]);
        } catch (Throwable $e) {
            $this->warn('评测入库失败：'.$e->getMessage());
        }
    }
}
