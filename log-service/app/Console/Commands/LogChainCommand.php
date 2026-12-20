<?php

namespace App\Console\Commands;

use App\Log\LogChain;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 日志哈希链（Y5 / F6）：
 *   log:chain verify [--incremental] [--no-record]   走链校验（全量；--incremental 从上一次通过的校验末尾接着查），结果记 log_chain_checks；坏了退出码 1
 *   log:chain anchor [--day=YYYY-MM-DD]              给某天（UTC，缺省昨天）写库外锚点 + 链节归档；幂等，已有且不一致报 conflict（退出码 1）
 *   log:chain status                                 链头、条数、最近一次校验、最近一个锚点
 * 只输出数字、哈希与文件名，不输出任何日志正文。
 */
class LogChainCommand extends Command
{
    protected $signature = 'log:chain {action : verify|anchor|status} {--day= : anchor 的日期（UTC）} {--incremental : verify 只查上次通过之后的} {--no-record : verify 不写 log_chain_checks}';

    protected $description = '日志中心：哈希链校验 / 每日锚点与归档';

    public function handle(): int
    {
        return match ((string) $this->argument('action')) {
            'verify' => $this->verify(),
            'anchor' => $this->anchor(),
            'status' => $this->status(),
            default => $this->fail2('用法：log:chain verify|anchor|status'),
        };
    }

    private function verify(): int
    {
        $t0 = hrtime(true);
        $from = null;
        if ($this->option('incremental')) {
            $last = DB::table('log_chain_checks')->where('ok', true)->orderByDesc('id')->value('to_seq');
            $from = $last !== null ? max(1, (int) $last) : null;   // 从上次末尾那一节开始（含），把衔接也查进去
        }
        $r = LogChain::verify($from === null, $from);
        $ms = (int) ((hrtime(true) - $t0) / 1e6);
        if (! $this->option('no-record')) {
            DB::table('log_chain_checks')->insert([
                'at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s'),
                'mode' => $r['mode'], 'ok' => $r['ok'], 'from_seq' => $r['from_seq'], 'to_seq' => $r['to_seq'], 'checked' => $r['checked'],
                'broken_links' => $r['broken_links'], 'mismatches' => $r['mismatches'], 'missing' => $r['missing'], 'pruned' => $r['pruned'],
                'unchained' => $r['unchained'], 'anchors_checked' => $r['anchors_checked'], 'anchor_mismatches' => $r['anchor_mismatches'],
                'first_problem_seq' => $r['first_problem_seq'],
                'problems_json' => $r['problems'] === [] ? null : json_encode($r['problems'], JSON_UNESCAPED_SLASHES),
                'duration_ms' => $ms,
            ]);
        }
        $this->line(sprintf('%s mode=%s seq=%d..%d checked=%d broken=%d changed=%d missing=%d pruned=%d unchained=%d anchors=%d anchor_bad=%d %dms',
            $r['ok'] ? 'OK' : 'BROKEN', $r['mode'], $r['from_seq'], $r['to_seq'], $r['checked'], $r['broken_links'], $r['mismatches'], $r['missing'],
            $r['pruned'], $r['unchained'], $r['anchors_checked'], $r['anchor_mismatches'], $ms));
        foreach ($r['problems'] as $p) {
            $this->line('  '.json_encode($p, JSON_UNESCAPED_SLASHES));
        }

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }

    private function anchor(): int
    {
        $d = (string) ($this->option('day') ?? '');
        try {
            $day = $d === '' ? CarbonImmutable::now('UTC')->subDay() : CarbonImmutable::createFromFormat('!Y-m-d', $d, 'UTC');
            if ($day === false || ($d !== '' && $day->format('Y-m-d') !== $d)) {
                return $this->fail2('--day 格式 YYYY-MM-DD');
            }
            $r = LogChain::anchorDay($day);
        } catch (Throwable $e) {
            return $this->fail2('写锚点失败：'.mb_substr($e->getMessage(), 0, 200));
        }
        $this->line(sprintf('day=%s anchor=%s archive=%s last_seq=%d entries_day=%d', $r['day'], $r['anchor'], $r['archive'], $r['last_seq'], $r['entries_day']));

        return $r['anchor'] === 'conflict' ? self::FAILURE : self::SUCCESS;
    }

    private function status(): int
    {
        $h = LogChain::head();
        $this->line('enabled='.(LogChain::enabled() ? 'yes' : 'no').' tables='.implode(',', LogChain::tables()));
        $this->line($h === null ? 'head=（空链）' : sprintf('head seq=%d hash=%s entries=%d', $h['seq'], $h['hash'], $h['entries']));
        $c = DB::table('log_chain_checks')->orderByDesc('id')->first();
        $this->line($c === null ? 'last_check=（没有）' : sprintf('last_check at=%s mode=%s ok=%s seq=%d..%d', $c->at, $c->mode, $c->ok ? 'yes' : 'no', $c->from_seq, $c->to_seq));
        $files = LogChain::anchorFiles(LogChain::anchorDir());
        $this->line('anchors='.count($files).($files === [] ? '' : ' last='.basename((string) end($files))));

        return self::SUCCESS;
    }

    private function fail2(string $msg): int
    {
        $this->error($msg);

        return self::FAILURE;
    }
}
