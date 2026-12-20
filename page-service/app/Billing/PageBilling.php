<?php

namespace App\Billing;

use App\Models\AssistRun;
use App\Support\Billing\BillingClient;
use App\Support\Billing\BillingDenied;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * page-service 和 billing-service 之间的那层（契约 §3 / §7 B 包）。
 *
 *  - 页面助手一轮任务（page_assist_runs，FLOW）是大任务：开工前占一个「同时运行的 AI 任务」槽位（ai_concurrent_runs）
 *    并预留 1 次；billing 不可用时直接拒（503 BILLING_UNAVAILABLE，D11——以前问不到额度一律放行，这里改成 fail-closed）。
 *    这一轮结束时（做完、失败、被停）：真调过模型的按预留提交 1 次，一次模型都没调的释放预留；槽位都还。
 *  - 算力点（ai_points）不在这里交：助手每次模型调用照旧经 ai-service 的 POST /internal/usage 记账，
 *    由 ai-service 统一交给 billing（同一个幂等键只交一次），这里再交就记两遍了。
 *  - 单次 AI 任务上限（ai_run_max_points，CAP）：Runner 每一圈看这一轮累计的点数，到了就停。
 *  - 截图（screenshots）、编译（page_builds）按次计；页面数（max_custom_pages）、存储（storage_mb）是存量，新建前查。
 *  - 委托归属（AIK，W3 的透传方式）：ai-service 按需求书交来的任务带委托归属（X-Delegate-Id / payer_company_id，
 *    记在任务状态 state.delegate），预留与提交都原样带给 billing；没有归属时与原来一字不差。
 */
final class PageBilling
{
    public const METER_RUNS = 'page_assist_runs';

    public const METER_CONCURRENT = 'ai_concurrent_runs';

    public const METER_RUN_CAP = 'ai_run_max_points';

    public function __construct(private readonly BillingClient $billing) {}

    public function client(): BillingClient
    {
        return $this->billing;
    }

    /**
     * 一轮助手任务开工前：占槽位 + 预留 1 次。回要记在任务上的计费信息。
     *
     * @param  array<string, mixed>|null  $delegate  委托归属 {delegate_id, payer_company_id}；没有传 null
     * @return array{key: string, rid: ?string, slot: ?string, delegate?: array{delegate_id: int, payer_company_id: int}}
     *
     * @throws BillingDenied 不够（402）、并发满了（409）、billing 不可用（503）——都原样给前端
     */
    public function startAssist(int $companyId, int $pageId, int $userId, ?array $delegate = null): array
    {
        $delegate = BillingClient::delegate($delegate);
        $ttl = (int) config('billing.reserve_ttl', 1800);
        $slot = 'page-assist:'.$pageId;
        $taken = $this->billing->acquire($companyId, self::METER_CONCURRENT, $slot, $ttl, $userId, true);
        $key = 'assist:'.$pageId.':'.bin2hex(random_bytes(8));
        try {
            $rid = $this->billing->reserve($companyId, self::METER_RUNS, 1, $key, $ttl, $userId, true, $delegate);
        } catch (BillingDenied $e) {
            if ($taken) {
                $this->billing->releaseSlot($companyId, self::METER_CONCURRENT, $slot, $userId);
            }

            throw $e;
        }

        $out = ['key' => $key, 'rid' => $rid, 'slot' => $taken ? $slot : null];

        return $delegate === null ? $out : $out + ['delegate' => $delegate];
    }

    /**
     * 开工没成（任务没建起来）：把刚占的都还回去。
     *
     * @param  array{key: string, rid: ?string, slot: ?string}  $b
     */
    public function abortAssist(int $companyId, array $b, int $userId): void
    {
        $this->billing->release($companyId, $b['rid'], $userId);
        if ($b['slot'] !== null) {
            $this->billing->releaseSlot($companyId, self::METER_CONCURRENT, $b['slot'], $userId);
        }
    }

    /**
     * 一轮任务结束（RunCloser 调）。只结一次：结过的在任务状态上记 settled。任何异常只记日志，不能挡住收尾。
     */
    public function finishAssist(AssistRun $run): void
    {
        $b = $run->state['billing'] ?? null;
        if (! is_array($b) || ! empty($b['settled'])) {
            return;
        }
        try {
            $companyId = (int) $run->company_id;
            $delegate = self::runDelegate($run);
            if ((int) $run->calls > 0) {
                $this->billing->commit($companyId, self::METER_RUNS, 1, (string) $b['key'], [
                    'ref_type' => 'pg_assist_run', 'ref_id' => $run->id,
                    'detail' => ['page_id' => $run->page_id, 'rounds' => $run->rounds, 'points' => round((float) $run->points, 2), 'status' => $run->status],
                ], $b['rid'] ?? null, (int) $run->user_id, $delegate);
            } else {
                // 一次模型都没调就结束了（马上被停、排队时就失败）：不算一次
                $this->billing->release($companyId, $b['rid'] ?? null, (int) $run->user_id);
            }
            if (! empty($b['slot'])) {
                $this->billing->releaseSlot($companyId, self::METER_CONCURRENT, (string) $b['slot'], (int) $run->user_id);
            }
        } catch (Throwable $e) {
            Log::warning('page.billing.finish_failed', ['run_id' => $run->id, 'error' => $e->getMessage()]);
        }
        $state = $run->state ?? [];
        $state['billing']['settled'] = true;
        $run->state = $state;
    }

    /**
     * 这一轮任务的委托归属：开工时记在 billing 段里的为准，旧任务退回 state.delegate；都没有回 null。
     *
     * @return array{delegate_id: int, payer_company_id: int}|null
     */
    public static function runDelegate(AssistRun $run): ?array
    {
        $state = is_array($run->state) ? $run->state : [];
        $b = is_array($state['billing'] ?? null) ? $state['billing'] : [];
        $ctx = is_array($b['delegate'] ?? null) ? $b['delegate'] : (is_array($state['delegate'] ?? null) ? $state['delegate'] : null);

        return BillingClient::delegate($ctx);
    }

    /** 单次 AI 任务最多消耗多少点；不限 / 问不到回 null */
    public function runCap(int $companyId): ?float
    {
        $cap = $this->billing->limit($companyId, self::METER_RUN_CAP);

        return $cap === null || $cap < 0 ? null : $cap;
    }

    /**
     * 每晚上报存量（billing:stock-report 调）：自定义页面数、存储（版本源码 + 编译产物 + 截图，MB）。
     *
     * @return int 报了几家企业
     */
    public function reportStock(): int
    {
        $pages = DB::table('pg_pages')->selectRaw('company_id, COUNT(*) AS n')->groupBy('company_id')->pluck('n', 'company_id')->all();
        $bytes = [];
        foreach (DB::table('pg_versions')->selectRaw('company_id, SUM(bundle_bytes) + SUM(LENGTH(source)) AS b')->groupBy('company_id')->get() as $row) {
            $bytes[(int) $row->company_id] = ($bytes[(int) $row->company_id] ?? 0) + (int) $row->b;
        }
        foreach (DB::table('pg_assist_shots')->selectRaw('company_id, SUM(bytes) AS b')->groupBy('company_id')->get() as $row) {
            $bytes[(int) $row->company_id] = ($bytes[(int) $row->company_id] ?? 0) + (int) $row->b;
        }
        $companies = array_unique(array_merge(array_keys($pages), array_keys($bytes)));
        foreach ($companies as $companyId) {
            $this->billing->stockReport((int) $companyId, 'max_custom_pages', (float) ($pages[$companyId] ?? 0));
            $this->billing->stockReport((int) $companyId, 'storage_mb', ($bytes[$companyId] ?? 0) / 1048576);
        }

        return count($companies);
    }
}
