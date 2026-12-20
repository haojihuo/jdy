<?php

namespace App\Console\Commands;

use App\Domain\Companies\ProvisionDatabaseService;
use App\Models\Company;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * jdy2 overlay 新增文件（审计修复 Z-121）：重试卡在「开通中 / 开通失败」的企业。
 *
 * 建企业时开通（建库 + 跑租户迁移 + 建部门 + 菜单）可能比调用方的超时更久，或者中途失败：
 * 企业行已经写入，状态停在 creating / failed，上游没有任何自动重试的入口，用户只能看到一家进不去的企业。
 * 这个命令把停留超过 N 分钟的这类企业重新开通一遍（上游的 provision 本身是幂等的，并带企业级互斥锁）。
 * 每家企业每天最多重试几次，免得一家永远失败的企业每次都占用一轮。
 * 由 cron 每 5 分钟跑一次（cron 由运维脚本安装）；手工执行：php artisan jdy2:retry-provision [--dry-run]
 */
class Jdy2RetryProvision extends Command
{
    protected $signature = 'jdy2:retry-provision
        {--minutes=5 : 停留超过多少分钟才重试}
        {--limit=5 : 一次最多处理多少家}
        {--max-per-day=6 : 每家企业每天最多重试多少次}
        {--dry-run : 只列出不执行}';

    protected $description = '重试停在 creating / failed 的企业开通（jdy2 overlay）';

    public function handle(ProvisionDatabaseService $provision): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $limit = max(1, (int) $this->option('limit'));
        $maxPerDay = max(1, (int) $this->option('max-per-day'));

        $companies = Company::query()
            ->whereIn('provision_status', ['creating', 'failed'])
            ->where('updated_at', '<=', now()->subMinutes($minutes))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($companies->isEmpty()) {
            $this->info('没有需要重试开通的企业');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($companies as $company) {
            $id = (int) $company->id;
            $counterKey = 'jdy2:provision-retry:'.now()->format('Ymd').':'.$id;
            $tried = (int) Cache::get($counterKey, 0);
            if ($tried >= $maxPerDay) {
                $this->line("  - company {$id}：今天已重试 {$tried} 次，跳过（需要人工排查 provision_error）");

                continue;
            }
            if ($this->option('dry-run')) {
                $this->line("  - company {$id}：{$company->provision_status}（dry-run，未执行）");

                continue;
            }

            Cache::put($counterKey, $tried + 1, 86400);
            $result = $provision->provision($company);
            $status = (string) ($result['status'] ?? 'failed');
            $this->line("  - company {$id}：{$status} ".(string) ($result['message'] ?? ''));
            if ($status === 'failed') {
                $failed++;
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
