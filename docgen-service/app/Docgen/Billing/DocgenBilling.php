<?php

namespace App\Docgen\Billing;

use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Support\Billing\BillingClient;
use App\Support\Billing\BillingDenied;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * docgen-service 和 billing-service 之间的那层（契约 §3 / §7 B 包）。
 *
 *  - 功能开关 f_docgen：开始生成（手工、流程结束后自动）前查；关着回 billing 原文 403。读（规则、上查下查）不拦。
 *  - 单据份数（docgen_docs，FLOW）：排任务时按这次要生成的张数整笔预留；一张单据真正建成（表单服务回 CREATED / REPLAYED）
 *    提交 1 份，幂等键用这张单据给表单服务的防重复键（dg:{link_key}:a{attempt}），重放、重试都只记一份；
 *    提交时带上任务的预留号和 keep_reservation：billing 从预留里扣掉这 1 份（预留随之变小），不会「预留 + 已用」两头占额度
 *    （复核 P2-15：以前不带预留号，批量期间同一份被算两次，并发时会误报 402）。
 *    任务全部结束时释放预留里剩下的部分（没建成的那些张）。
 *  - D11：一次只生成一张算小操作（billing 不可用时放行、用量记待补账）；一次多张是「单据批量生成」大任务，拒 503。
 *  - 存储：docgen 不存文件（生成出来的单据是表单记录，记录数归 forms-service 的 max_records），没有存量要报。
 */
final class DocgenBilling
{
    public const FEATURE = 'f_docgen';

    public const METER = 'docgen_docs';

    public function __construct(private readonly BillingClient $billing) {}

    /**
     * 排任务前：查功能开关并预留这次要生成的张数。
     *
     * @throws BillingDenied
     */
    public function reserveJob(int $companyId, string $runToken, int $count, int $userId): ?string
    {
        $this->billing->feature($companyId, self::FEATURE, $userId);
        if ($count <= 0) {
            return null;
        }

        return $this->billing->reserve($companyId, self::METER, (float) $count, 'job:'.$runToken, (int) config('billing.reserve_ttl', 1800), $userId, $count > 1);
    }

    public function release(int $companyId, ?string $reservationId): void
    {
        try {
            $this->billing->release($companyId, $reservationId);
        } catch (Throwable $e) {
            Log::warning('docgen.billing.release_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }
    }

    /** 一张单据建成了：提交 1 份。记账绝不能挡住建单的收尾：异常只记日志。 */
    public function docCreated(DgJob $job, DgJobItem $item, string $recordId): void
    {
        try {
            $rid = (string) ($job->billing_reservation_id ?? '');
            $this->billing->commit((int) $job->company_id, self::METER, 1.0, 'doc:'.$item->idemKey(), [
                'ref_type' => 'dg_job_item', 'ref_id' => $item->id,
                'detail' => ['job_id' => $job->id, 'rule_id' => $job->rule_id, 'record_id' => $recordId, 'trigger' => $job->trigger_type],
                'keep_reservation' => true,
            ], $rid !== '' ? $rid : null, (int) $item->actor_user_id);
        } catch (Throwable $e) {
            Log::error('docgen.billing.commit_failed', ['item_id' => $item->id, 'error' => $e->getMessage()]);
        }
    }

    /** 任务全部结束：整笔预留放掉 */
    public function jobFinished(DgJob $job): void
    {
        $rid = (string) ($job->billing_reservation_id ?? '');
        if ($rid === '') {
            return;
        }
        $this->release((int) $job->company_id, $rid);
        DgJob::query()->whereKey($job->id)->update(['billing_reservation_id' => null]);
    }
}
