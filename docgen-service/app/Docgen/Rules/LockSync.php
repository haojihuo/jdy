<?php

namespace App\Docgen\Rules;

use App\Docgen\Platform\ServiceAuth;
use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgRule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 「目标栏目只能由程序生成」：把哪些栏目现在锁着告诉 company-service（它据此把 effective-access 的 can_create 改成 false）。
 *
 * 一个栏目锁着 = 本企业有一条**启用的**、开了 lock_target 的规则以它为目标。规则停用、删除、关掉开关就解锁。
 *
 * 两条路：
 *  - push()：规则有变动时马上同步当前企业（企业号只从 CompanyContext 取）；
 *  - reconcileAll()：worker 每隔一阵把所有企业对一遍账，上一次 push 没成功、锁表被恢复成旧的，都靠它补回来。
 *    这是除了 worker 认领任务以外唯一跨企业读规则的地方：只读「企业号 + 目标栏目 + 开关」，结果只发给 company-service。
 * 同步内容是「这家企业锁着的全部栏目」，不是增量，发几遍结果都一样。
 */
class LockSync
{
    private const DUE_KEY = 'docgen:locks:reconciled';

    public function __construct(
        private readonly CompanyContext $context,
        private readonly string $baseUrl,
        private readonly string $token,
        private readonly int $timeout,
        private readonly int $interval,
    ) {}

    /**
     * 同步当前企业。成功返回 true；失败返回 false 并让下一次 worker 起来时马上对账。
     */
    public function push(): bool
    {
        $companyId = $this->context->id();
        $rules = DgRule::query()->where('status', DgRule::STATUS_ENABLED)
            ->get(['id', 'target_system_id', 'target_column_id', 'config']);
        $ok = $this->send(['companies' => [['company_id' => $companyId, 'locks' => $this->locksOf($rules)]], 'complete' => false]);
        if (! $ok) {
            Cache::forget(self::DUE_KEY);
        }

        return $ok;
    }

    /** worker 调：到时间了就对一遍账。返回 null = 还没到时间。 */
    public function reconcileIfDue(): ?bool
    {
        // add 只在键不存在时成功：同一时间段里只有一个 worker 进来
        if (! Cache::add(self::DUE_KEY, 1, $this->interval)) {
            return null;
        }
        $ok = $this->reconcileAll();
        if (! $ok) {
            Cache::forget(self::DUE_KEY);
        }

        return $ok;
    }

    /** 所有企业对一遍账：没有锁的企业不在名单里，company-service 那边一律解锁（complete=true）。 */
    public function reconcileAll(): bool
    {
        try {
            $byCompany = DgRule::acrossCompanies()->where('status', DgRule::STATUS_ENABLED)
                ->get(['id', 'company_id', 'target_system_id', 'target_column_id', 'config'])
                ->groupBy('company_id');
        } catch (Throwable $e) {
            // 自己的库读不出来时什么都不发：发一个空名单过去等于把所有企业都解锁
            Log::warning('docgen.locks.read_failed', ['error' => $e->getMessage()]);

            return false;
        }
        $companies = [];
        foreach ($byCompany as $companyId => $rules) {
            $locks = $this->locksOf($rules);
            if ($locks !== []) {
                $companies[] = ['company_id' => (int) $companyId, 'locks' => $locks];
            }
        }

        return $this->send(['companies' => $companies, 'complete' => true]);
    }

    /**
     * @param  iterable<DgRule>  $rules  已启用的规则
     * @return list<array{system_id: int, column_id: int}>
     */
    private function locksOf(iterable $rules): array
    {
        $locks = [];
        foreach ($rules as $rule) {
            if ((bool) ($rule->config['lock_target'] ?? false)) {
                $locks[(int) $rule->target_system_id.':'.(int) $rule->target_column_id] = [
                    'system_id' => (int) $rule->target_system_id, 'column_id' => (int) $rule->target_column_id,
                ];
            }
        }

        return array_values($locks);
    }

    /** @param  array<string, mixed>  $body */
    private function send(array $body): bool
    {
        if ($this->token === '') {
            return false;
        }
        try {
            $resp = Http::timeout($this->timeout)->acceptJson()
                // 这是服务对服务的整批对账（一次可以带多家企业），没有「哪家企业的哪个人」，所以不带身份头，
                // 只带两把口令：锁表接口自己认的 X-Docgen-Internal-Token，和平台服务之间的公共内部口令
                ->withHeaders(['X-Docgen-Internal-Token' => $this->token] + ServiceAuth::token())
                ->put($this->baseUrl.'/api/v1/internal/docgen/column-locks', $body);
            if ($resp->successful() && $resp->json('ok') === true) {
                return true;
            }
            Log::warning('docgen.locks.sync_rejected', ['status' => $resp->status()]);
        } catch (Throwable $e) {
            Log::warning('docgen.locks.sync_failed', ['error' => $e->getMessage()]);
        }

        return false;
    }
}
