<?php

namespace App\Console\Commands;

use App\Domain\Companies\ProvisionDatabaseService;
use App\Models\Company;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-121）：重试卡在「开通中 / 开通失败」的企业。
 *
 * 建企业时开通（建库 + 跑租户迁移 + 建部门 + 菜单）可能比调用方的超时更久，或者中途失败：
 * 企业行已经写入，状态停在 creating / failed，上游没有任何自动重试的入口，用户只能看到一家进不去的企业。
 * 这个命令把停留超过 N 分钟的这类企业重新开通一遍（上游的 provision 本身是幂等的，并带企业级互斥锁）。
 * 每家企业每天最多重试几次，免得一家永远失败的企业每次都占用一轮。
 * 沙箱企业（含已拆掉的）不归这里管：拆沙箱时企业会被标成 failed，重新开通等于把删掉的库又建回来；
 * 没建成的沙箱由发起的功能再调一次「建沙箱」接口接着建（同一委托号会接着原来那家）。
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
            ->tap(fn (Builder $q) => $this->withoutSandboxes($q))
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

    /**
     * 沙箱不归这里管，按登记表排除。登记表读不到时不能让真企业也跟着停：改按编码前缀认沙箱。
     * 找不到这张表也走前缀：没装过、没权限、表坏了，hasTable 都回 false，分不出来。
     */
    private function withoutSandboxes(Builder $q): Builder
    {
        try {
            if (Schema::hasTable(SandboxCompanies::TABLE)) {
                DB::table(SandboxCompanies::TABLE)->limit(1)->value('company_id');   // 先试读，读不了就到下面

                return $q->whereNotIn('id', static fn ($s) => $s->select('company_id')->from(SandboxCompanies::TABLE));
            }
        } catch (Throwable) {
            Log::warning('jdy2.sandbox.registry_unreadable', ['where' => 'retry-provision']);
        }

        return $q->where('code', 'not like', SandboxCompanies::CODE_PREFIX.'%');
    }
}
