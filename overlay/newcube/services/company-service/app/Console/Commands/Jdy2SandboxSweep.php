<?php

namespace App\Console\Commands;

use App\Http\Controllers\Jdy2SandboxCompaniesController;
use App\Services\Tenant\TenantConnectionManager;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use App\Support\Jdy2\Sandbox\SandboxLeftovers;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 overlay 新增文件（契约 88 §9 每小时兜底）。由 cron 每小时跑一次；手工看：php artisan jdy2:sandbox-sweep --report-only
 *
 * 只动「AI 换角色试用」自己登记过的沙箱（委托号 8800000001～8800499000）：
 *   - 登记说拆了、库还在的：再删一次；
 *   - 登记了 12 小时还没拆的（试用一次最长 15 分钟，拆除重试最长 6 小时）：替它拆。
 * 合作伙伴、应用市场的沙箱：登记说拆了、库还在的，只报告是哪家、哪种库、多大、最后写入时间，不删（主会话 2026-12-25 定）。
 * 登记表读不到就什么都不做；没登记过的库一律不碰。
 */
class Jdy2SandboxSweep extends Command
{
    private const MIN = 8800000001;

    private const MAX = 8800499000;

    protected $signature = 'jdy2:sandbox-sweep {--report-only : 只看不拆} {--limit=50 : 一次最多拆几间}';

    protected $description = '沙箱兜底：试用间没拆干净的接着拆，别的沙箱只报告（jdy2 overlay）';

    public function handle(Jdy2SandboxCompaniesController $sandboxes, SandboxLeftovers $leftovers): int
    {
        try {
            $rows = DB::table(SandboxCompanies::TABLE)->orderBy('id')->get(['id', 'company_id', 'delegation_id', 'delegation_no', 'status', 'destroyed_at', 'created_at']);
        } catch (Throwable $e) {
            Log::error('jdy2.sandbox.sweep_registry_unreadable', ['error' => mb_substr($e->getMessage(), 0, 300)]);
            $this->error('登记表读不到，什么都没做');

            return self::FAILURE;
        }
        $budget = max(1, (int) $this->option('limit'));
        $bad = 0;
        foreach ($rows as $row) {
            $cid = (int) $row->company_id;
            $mine = $row->delegation_id >= self::MIN && $row->delegation_id <= self::MAX;
            $gone = $row->destroyed_at !== null;
            if (! $gone && ! ($mine && $row->created_at !== null && $row->created_at <= now()->subHours(12)->toDateTimeString())) {
                continue;   // 正在用的，或者不归这里管
            }
            try {
                $left = $leftovers->of(app(TenantConnectionManager::class)->tenantMysqlDatabaseName($cid));
            } catch (Throwable $e) {
                $bad++;
                Log::warning('jdy2.sandbox.sweep_check_failed', ['company_id' => $cid, 'error' => mb_substr($e->getMessage(), 0, 200)]);

                continue;
            }
            if ($gone && $left === []) {
                continue;
            }
            $bad++;
            $say = $cid.' '.($mine ? '试用间' : '合作伙伴或应用市场（'.($row->delegation_no ?: $row->delegation_id).'）').' '.($gone ? '登记 '.$row->destroyed_at.' 已拆，库还在' : '登记 '.$row->created_at.'，一直没拆').'：'
                .implode('；', array_map(static fn (array $l): string => ($l['kind'] === 'mysql' ? 'MySQL' : 'Mongo').' '.$l['kb'].'KB，最后写入 '.($l['last_write'] ?? '查不出'), $left));
            Log::error('jdy2.sandbox.leftover', ['company_id' => $cid, 'delegation_id' => (int) $row->delegation_id, 'tryrun' => $mine, 'status' => $row->status, 'left' => $left]);
            if (! $mine || $this->option('report-only') || $budget-- <= 0) {
                $this->warn($say.' → 只报告');

                continue;
            }
            $r = $sandboxes->destroy(Request::create('/', 'DELETE', $gone ? ['redrop' => 1] : []), $cid)->getData(true);
            $this->line($say.' → '.($r['code'] === 'OK' ? '拆了' : '没拆成 '.$r['code']));
        }
        $this->info($bad === 0 ? '没有残留' : "有 {$bad} 间要留意");

        return self::SUCCESS;
    }
}
