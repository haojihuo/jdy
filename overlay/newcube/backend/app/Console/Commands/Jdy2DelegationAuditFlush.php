<?php

namespace App\Console\Commands;

use App\Support\Jdy2\Jdy2DelegationAuditSpool;
use App\Support\Jdy2\Jdy2DelegationPartnerClient;
use Illuminate\Console\Command;

/**
 * jdy2 合作伙伴 F 包（overlay 新增文件）：把委托审计 spool 投递给 partner-service（POST /internal/partner/audit/ingest）。
 * 每分钟跑一次（Jdy2DelegationServiceProvider 注册进 schedule；网关若没有 schedule:run 的 cron，要单独加一行，见交接单）。
 *
 * 幂等靠 request_id（partner 侧唯一）：一个文件中途失败就整个文件留着下次重投，重复的那部分 partner 会忽略。
 * 投递成功才删文件。retry-*.jsonl 是写后镜像补登失败的记录，逐条重试 PUT data-changes/{id}。
 */
class Jdy2DelegationAuditFlush extends Command
{
    protected $signature = 'jdy2:delegation-audit-flush {--all : 连当前这一分钟的文件也投}';

    protected $description = '投递委托审计 spool 到 partner-service（F 包）';

    public function handle(): int
    {
        $batch = (int) config('jdy2_delegation.flush_batch', 200);
        $sent = 0;
        $failedFiles = 0;

        foreach (Jdy2DelegationAuditSpool::readyFiles('audit', (bool) $this->option('all')) as $file) {
            $items = [];
            foreach ((array) @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $row = json_decode((string) $line, true);
                if (is_array($row) && isset($row['request_id'])) {
                    $items[] = $row;
                }
            }
            $ok = true;
            foreach (array_chunk($items, $batch) as $chunk) {
                if (! Jdy2DelegationPartnerClient::ingest($chunk)) {
                    $ok = false;
                    break;
                }
                $sent += count($chunk);
            }
            if ($ok) {
                @unlink($file);
            } else {
                $failedFiles++;
                break; // partner 不在线：后面的文件也不用试了，下一分钟再来
            }
        }

        foreach (Jdy2DelegationAuditSpool::readyFiles('retry', (bool) $this->option('all')) as $file) {
            $left = [];
            foreach ((array) @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $row = json_decode((string) $line, true);
                if (! is_array($row) || (int) ($row['change_id'] ?? 0) <= 0) {
                    continue;
                }
                if (! Jdy2DelegationPartnerClient::finishChange((int) $row['change_id'], (array) ($row['body'] ?? []))) {
                    $left[] = $line;
                }
            }
            if ($left === []) {
                @unlink($file);
            } else {
                @file_put_contents($file, implode("\n", $left)."\n", LOCK_EX);
            }
        }

        $this->info("sent={$sent} failed_files={$failedFiles}");

        return $failedFiles > 0 ? self::FAILURE : self::SUCCESS;
    }
}
