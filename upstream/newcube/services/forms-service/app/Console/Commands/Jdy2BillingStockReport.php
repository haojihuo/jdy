<?php

namespace App\Console\Commands;

use App\Jdy2Billing\BillingClient;
use App\Jdy2Billing\FormsQuota;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：每晚把各企业的表单记录数报给 billing（契约 §5.2 POST /stock-report，meter=max_records），
 * 用于费用中心展示和对账。企业清单取租户库名（tenant.db_prefix + 企业 id）。
 */
class Jdy2BillingStockReport extends Command
{
    protected $signature = 'jdy2:billing-stock-report {--company= : 只报这一家}';

    protected $description = 'jdy2: 向 billing 上报各企业表单记录数';

    public function handle(): int
    {
        if (! BillingClient::configured()) {
            $this->warn('billing 未配置（BILLING_INTERNAL_TOKEN 为空），跳过');

            return self::SUCCESS;
        }
        $ids = $this->option('company') ? [(int) $this->option('company')] : $this->companyIds();
        $ok = 0;
        $fail = 0;
        foreach ($ids as $cid) {
            if ($cid <= 0) {
                continue;
            }
            $n = FormsQuota::countRecordsNow($cid);
            if ($n === null) {
                $fail++;

                continue;
            }
            $res = BillingClient::post('/stock-report', $cid, 0, ['meter' => 'max_records', 'value' => $n]);
            ($res !== null && $res['status'] < 300) ? $ok++ : $fail++;
        }
        $this->info("上报 {$ok} 家，失败 {$fail} 家");

        return self::SUCCESS;
    }

    /** @return list<int> */
    private function companyIds(): array
    {
        $prefix = (string) config('tenant.db_prefix', 'company_');
        $rows = DB::connection((string) config('tenant.mysql_template_connection', 'mysql'))
            ->table('information_schema.SCHEMATA')
            ->where('SCHEMA_NAME', 'like', str_replace('_', '\_', $prefix).'%')
            ->pluck('SCHEMA_NAME');
        $ids = [];
        foreach ($rows as $name) {
            $rest = substr((string) $name, strlen($prefix));
            if (ctype_digit($rest)) {
                $ids[] = (int) $rest;
            }
        }

        return $ids;
    }
}
