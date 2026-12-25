<?php

namespace App\Console\Commands;

use App\Jdy2Billing\BillingClient;
use App\Models\OssFile;
use Illuminate\Console\Command;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：每晚把各企业附件占用报给 billing（契约 §5.2 POST /stock-report，meter=storage_mb，单位 MB，向上取整到 2 位小数）。
 * 只报本服务（oss-service，请求头 X-Service-Name）自己的附件占用；billing 按企业 + 服务分别存、再求和，不会和 page / survey / weboffice 的上报互相覆盖。
 * 口径同上传检查：回收站里的也算。
 */
class Jdy2BillingStockReport extends Command
{
    protected $signature = 'jdy2:billing-stock-report';

    protected $description = 'jdy2: 向 billing 上报各企业附件存储占用';

    public function handle(): int
    {
        if (! BillingClient::configured()) {
            $this->warn('billing 未配置（BILLING_INTERNAL_TOKEN 为空），跳过');

            return self::SUCCESS;
        }
        $ok = 0;
        $fail = 0;
        $rows = OssFile::query()->withTrashed()
            ->selectRaw('enterprise_id, SUM(size) AS bytes')
            ->groupBy('enterprise_id')
            ->get();
        foreach ($rows as $row) {
            $cid = (int) $row->enterprise_id;
            if ($cid <= 0) {
                continue;
            }
            $row->bytes = \App\Jdy2Billing\TrashedSystems::usedBytes($cid); // jdy2-close: report —— 和上传时判的是同一个数
            // 整数运算向上取整到 0.01 MB，避免浮点误差把 1.00 算成 1.01
            $mb = intdiv(max(0, (int) $row->bytes) * 100 + 1048575, 1048576) / 100;
            $res = BillingClient::post('/stock-report', $cid, 0, ['meter' => 'storage_mb', 'value' => $mb]);
            ($res !== null && $res['status'] < 300) ? $ok++ : $fail++;
        }
        $this->info("上报 {$ok} 家，失败 {$fail} 家");

        return self::SUCCESS;
    }
}
