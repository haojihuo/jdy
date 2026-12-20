<?php

namespace App\Console\Commands;

use App\Domain\Guide\GuideEvaluator;
use App\Domain\Guide\Models\GuideEval;
use Illuminate\Console\Command;

/**
 * 教程问答评测。真实调用模型，会产生费用；题目 resources/guide/eval/cases.json。
 *
 *   php artisan ai:guide-eval --shard=1/4 --out=/tmp/g      每片写一个 jsonl，可几片同时跑；中断后重跑会跳过已完成的题
 *   php artisan ai:guide-eval --merge --out=/tmp/g          汇总入库，「教程资料库 → 质量评测」看得到
 */
class GuideEvalCommand extends Command
{
    protected $signature = 'ai:guide-eval {--shard=1/1} {--cases=cases : 题库文件名：cases、cases-blind（盲测题，不用来调提示词）、cases-needs（整段业务需求）} {--only= : 只跑这些题号，逗号分隔} {--out= : 结果目录} {--merge : 汇总各片结果并入库}';

    protected $description = '跑教程问答的固定题集并打分';

    public function handle(GuideEvaluator $evaluator): int
    {
        $set = in_array($this->option('cases'), ['cases-blind', 'cases-needs'], true) ? $this->option('cases') : 'cases';
        $doc = json_decode((string) @file_get_contents(resource_path("guide/eval/{$set}.json")), true);
        $cases = is_array($doc['cases'] ?? null) ? $doc['cases'] : [];
        $dir = rtrim((string) ($this->option('out') ?: storage_path('app/guide-eval')), '/');
        if ($cases === [] || (! is_dir($dir) && ! mkdir($dir, 0750, true))) {
            $this->error($cases === [] ? '没有题目' : '结果目录建不了');

            return self::FAILURE;
        }
        $done = [];
        foreach (glob($dir.'/shard-*.jsonl') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                if (is_array($r = json_decode($line, true))) {
                    $done[$r['id']] = $r;
                }
            }
        }
        if ($this->option('merge')) {
            $rows = array_values(array_filter(array_map(static fn (array $c): ?array => $done[$c['id']] ?? null, $cases)));
            $summary = ['set' => $set] + GuideEvaluator::summary($rows, count($cases));
            GuideEval::query()->create(['summary' => $summary, 'results' => $rows]);
            $this->line((string) json_encode($summary, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        if (preg_match('#^([1-9]\d?)/([1-9]\d?)$#', (string) $this->option('shard'), $m) !== 1 || (int) $m[1] > (int) $m[2]) {
            $this->error('--shard 写成 1/4 这样');

            return self::FAILURE;
        }
        $only = array_filter(explode(',', (string) $this->option('only')));
        foreach ($cases as $i => $case) {
            if ($only !== [] ? ! in_array($case['id'], $only, true) : ($i % (int) $m[2] !== (int) $m[1] - 1 || (isset($done[$case['id']]) && empty($done[$case['id']]['error'])))) {
                continue;
            }
            $r = $evaluator->run($case);
            file_put_contents($dir.'/shard-'.$m[1].'.jsonl', json_encode($r, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n", FILE_APPEND);
            $this->line(sprintf('%s %s %s %dms', $r['pass'] ? '对' : '错', $r['id'], $r['support'] ?? '-', $r['ms']));
        }

        return self::SUCCESS;
    }
}
