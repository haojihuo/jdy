<?php

namespace App\Survey\Billing;

use App\Models\Survey;
use App\Models\SurveyResponse;
use App\Support\Billing\BillingClient;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * survey-service 和 billing-service 之间的那层（契约 §3 / §7 B 包）。
 *
 *  - 功能开关 f_survey：管理端写操作（建、改、复制、发布、恢复、模板）过中间件；填写端（含公开填写）不拦。
 *  - 问卷数（max_surveys，STOCK）：新建 / 复制 / 用模板建前查，当前数由本服务数。
 *  - 答卷（survey_responses，FLOW）：**超了仍收**（契约 §3）——答卷先存下来，再交 1 份；
 *    超额（快照判定已满，或 billing 回 402）只在答卷上打 over_quota 标记，提醒由 billing 按阈值发给管理员。
 *  - 存储（storage_mb，STOCK）：收附件前按文件大小查一次；每晚 billing:stock-report 上报本服务的附件总量。
 *  - billing 不可用：都是小操作，放行；答卷用量进待补账。
 */
final class SurveyBilling
{
    public function __construct(private readonly BillingClient $billing) {}

    public function client(): BillingClient
    {
        return $this->billing;
    }

    /** 新建一份问卷前（STOCK）。不够抛 BillingDenied（402，原样透传）。 */
    public function assertCanCreate(int $companyId, int $userId): void
    {
        $current = (float) Survey::query()->where('company_id', $companyId)->count();
        $this->billing->check($companyId, 'max_surveys', 1, $current, $userId);
    }

    /** 收一个附件前（STOCK，按 MB）。当前用量取 billing 快照（各服务每晚上报的合计）。 */
    public function assertStorage(int $companyId, int $bytes): void
    {
        $this->billing->check($companyId, 'storage_mb', BillingClient::mb($bytes));
    }

    /** 答卷已经存下：交 1 份；超额只打标记，不退回答卷。任何异常只记日志。 */
    public function responseStored(SurveyResponse $response, int $userId = 0): void
    {
        if (! $this->billing->enabled()) {
            return;
        }
        try {
            $companyId = (int) $response->company_id;
            $over = $this->fullBySnapshot($companyId);
            $r = $this->billing->commit($companyId, 'survey_responses', 1.0, 'response:'.$response->id, [
                'ref_type' => 'survey_response', 'ref_id' => $response->id, 'detail' => ['survey_id' => $response->survey_id],
            ], null, $userId);
            if ($over || $r->isDenied()) {
                SurveyResponse::query()->whereKey($response->id)->update(['over_quota' => true]);
            }
        } catch (Throwable $e) {
            Log::warning('survey.billing.response_failed', ['response_id' => $response->id, 'error' => $e->getMessage()]);
        }
    }

    /** 快照里本月答卷已经到顶（且不能余额续用）：这一份算超额 */
    private function fullBySnapshot(int $companyId): bool
    {
        $snap = $this->billing->entitlements($companyId);
        if ($snap === null || BillingClient::unrestricted($snap) || ! empty($snap['overage_enabled'])) {
            return false;
        }
        $m = BillingClient::meter($snap, 'survey_responses');
        if ($m === null || ! is_numeric($m['limit'] ?? null) || (float) $m['limit'] < 0) {
            return false;
        }

        return (float) ($m['used'] ?? 0) + 1 > (float) $m['limit'];
    }

    /** 每晚上报存量：问卷数、附件占用（MB）。回报了几家企业。 */
    public function reportStock(): int
    {
        $surveys = DB::table('surveys')->whereNull('deleted_at')->selectRaw('company_id, COUNT(*) AS n')->groupBy('company_id')->pluck('n', 'company_id')->all();
        $bytes = DB::table('survey_files')->selectRaw('company_id, SUM(size) AS b')->groupBy('company_id')->pluck('b', 'company_id')->all();
        $companies = array_unique(array_merge(array_keys($surveys), array_keys($bytes)));
        foreach ($companies as $companyId) {
            $this->billing->stockReport((int) $companyId, 'max_surveys', (float) ($surveys[$companyId] ?? 0));
            $this->billing->stockReport((int) $companyId, 'storage_mb', (int) ($bytes[$companyId] ?? 0) / 1048576);
        }

        return count($companies);
    }
}
