<?php

namespace App\Console\Commands;

use App\Jdy2Formula\FormulaLog;
use Illuminate\Console\Command;

/**
 * 公式核对的统计：看「只记录」期间有多少对不上、都在哪几个字段，帮着判断能不能改成拦截。
 * 只读日志，不连数据库。多台机器时把各台的日志文件收到一起，用 --file 指定。
 */
class Jdy2FormulaStats extends Command
{
    protected $signature = 'jdy2:formula-stats {--days=7 : 看最近几天} {--company= : 只看一个企业} {--file=* : 直接指定日志文件} {--json : 输出 JSON}';

    protected $description = '公式服务端核对：对不上的统计和能否转为拦截';

    public function handle(): int
    {
        $files = (array) $this->option('file') ?: FormulaLog::files((string) config('jdy2_formula.log_path', ''), (int) $this->option('days'));
        $s = self::summarize($files, $this->option('company') !== null ? (int) $this->option('company') : null);
        if ($this->option('json')) {
            $this->line((string) json_encode($s, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        $this->line("日志文件 ".count($files)." 个，{$s['days']} 天；带公式的保存 {$s['saves']} 次，核对 {$s['cells']} 格");
        $this->line("对不上 {$s['problem_saves']} 次（{$s['problem_cells']} 格），算不准 {$s['unverified_saves']} 次，核对程序出错 {$s['errors']} 次；耗时 中位 {$s['ms_p50']} 毫秒，95% 在 {$s['ms_p95']} 毫秒内");
        $this->line('说明项：'.json_encode($s['notes'], JSON_UNESCAPED_UNICODE));
        if ($s['fields'] !== []) {
            $this->table(['企业', '应用', '栏目', '字段 id', '动作', '原因', '差别', '次数', '涉及人数'], array_map(static fn (array $f): array => array_values($f), array_slice($s['fields'], 0, 50)));
        }
        if ($s['unverified'] !== []) {
            $this->line('算不准的字段（开拦截后，审批条件用到它们会让提交人先找管理员）：');
            $this->table(['企业', '应用', '栏目', '字段 id', '原因', '次数'], array_map(static fn (array $f): array => array_values($f), array_slice($s['unverified'], 0, 50)));
        }
        foreach ($s['blockers'] as $b) {
            $this->warn('还不能转拦截：'.$b);
        }
        if ($s['blockers'] === []) {
            $this->info('数据上可以转为拦截；转之前再人工看一遍上面两张表');
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $files
     * @return array<string, mixed>
     */
    public static function summarize(array $files, ?int $company = null): array
    {
        $days = $ms = $notes = $fields = $unverified = [];
        $n = ['saves' => 0, 'cells' => 0, 'problem_saves' => 0, 'problem_cells' => 0, 'unverified_saves' => 0, 'errors' => 0];
        foreach ($files as $file) {
            $h = is_file((string) $file) ? @fopen((string) $file, 'r') : false;
            if ($h === false) {
                continue;
            }
            while (($line = fgets($h)) !== false) {
                $e = json_decode($line, true);
                if (! is_array($e) || ($company !== null && (int) ($e['company'] ?? 0) !== $company)) {
                    continue;
                }
                $days[substr((string) ($e['at'] ?? ''), 0, 10)] = true;
                if (isset($e['error'])) {
                    $n['errors']++;

                    continue;
                }
                $n['saves']++;
                $n['cells'] += (int) ($e['checked'] ?? 0);
                $ms[] = (float) ($e['ms'] ?? 0);
                foreach ((array) ($e['notes'] ?? []) as $k => $c) {
                    $notes[$k] = ($notes[$k] ?? 0) + (int) $c;
                }
                $where = [(int) ($e['company'] ?? 0), (int) ($e['system'] ?? 0), (int) ($e['column'] ?? 0)];
                $count = (int) ($e['problem_count'] ?? 0);
                $n['problem_cells'] += $count;
                $n['problem_saves'] += $count > 0 ? 1 : 0;
                foreach ((array) ($e['problems'] ?? []) as $p) {
                    $key = implode('/', [...$where, $p['field'], $p['action'], $p['why'], $p['gap'] ?? '']);
                    $fields[$key] ??= ['row' => [...$where, $p['field'], $p['action'], $p['why'], $p['gap'] ?? ''], 'n' => 0, 'users' => []];
                    $fields[$key]['n']++;
                    $fields[$key]['users'][(int) ($e['user'] ?? 0)] = true;
                }
                $un = (array) ($e['unverified'] ?? []);
                $n['unverified_saves'] += $un !== [] ? 1 : 0;
                foreach ($un as $field => $why) {
                    $key = implode('/', [...$where, $field, $why]);
                    $unverified[$key] ??= ['row' => [...$where, (string) $field, $why], 'n' => 0];
                    $unverified[$key]['n']++;
                }
            }
            fclose($h);
        }
        sort($ms);
        $at = static fn (float $q): float => $ms === [] ? 0.0 : $ms[(int) min(count($ms) - 1, floor(count($ms) * $q))];
        uasort($fields, static fn (array $a, array $b): int => $b['n'] <=> $a['n']);
        uasort($unverified, static fn (array $a, array $b): int => $b['n'] <=> $a['n']);
        $blockers = [];
        if (count($days) < 7) {
            $blockers[] = '记录不足 7 天（现在 '.count($days).' 天）';
        }
        if ($n['saves'] < 300) {
            $blockers[] = '带公式的保存不足 300 次（现在 '.$n['saves'].' 次）';
        }
        if ($n['errors'] > 0) {
            $blockers[] = '核对程序出过错（'.$n['errors'].' 次），先看 laravel 日志里的 jdy2.formula_check.failed';
        }
        if ($n['problem_saves'] > 0) {
            $blockers[] = '有 '.$n['problem_saves'].' 次对不上：每一类都要查清，确认是改了数据或手填，而不是服务端算错';
        }
        if ($at(0.95) > 200) {
            $blockers[] = '95% 的耗时超过 200 毫秒';
        }

        return ['days' => count($days)] + $n + ['ms_p50' => $at(0.5), 'ms_p95' => $at(0.95), 'notes' => $notes,
            'fields' => array_values(array_map(static fn (array $f): array => [...$f['row'], $f['n'], count($f['users'])], $fields)),
            'unverified' => array_values(array_map(static fn (array $f): array => [...$f['row'], $f['n']], $unverified)), 'blockers' => $blockers];
    }
}
