<?php

namespace App\Docgen\Auto;

use App\Docgen\Platform\WorkflowClient;
use App\Docgen\Rules\RuleConfig;
use App\Docgen\Tenancy\CompanyContext;
use App\Docgen\Writeback\WritebackRegistrar;
use App\Models\DgRule;
use App\Models\DgTrigger;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 自动生成的第一步：隔几秒问一次审批服务「最近有哪些流程结束了」，把该触发的记进 dg_triggers。
 * 只记账，不生成；生成由 TriggerRunner 接着做。
 *
 * 审批引擎不改，也不等它来通知：流程结束时它本来就会把实例的状态和结束时间写进库，这里只读。
 * 不会漏：每次都往回看 auto_lookback_seconds（比间隔长得多），隔一阵再做一次大对账（往回看一天），
 *         worker 停过、哪一次没问到，回头都补得上。
 * 不会重：dg_triggers 上「企业 + 规则 + 系统 + 审批实例」唯一，同一个实例问到多少次都只有一行。
 * 不补旧账：规则的 auto_since（启用、打开自动生成、改触发时机的时刻）之前结束的流程不记。
 *
 * 【跨企业】读规则是跨企业的（只读：企业号、来源栏目、触发时机、auto_since），
 * 读出来以后按企业分开，每家企业在自己的 CompanyContext 里问、在自己名下记，不会把甲企业的实例记到乙企业。
 *
 * 同一轮里还顺带登记回写（目标单据的流程通过 / 被拒绝时把结果写回上游）：问的是同一个接口，
 * 只是看「是不是某条带回写的规则的目标栏目」，做法在 WritebackRegistrar::scan。
 */
class TriggerScanner
{
    private const DUE_KEY = 'docgen:auto:scan';

    private const DEEP_KEY = 'docgen:auto:deep';

    public function __construct(
        private readonly CompanyContext $context,
        private readonly WorkflowClient $workflow,
        private readonly WritebackRegistrar $writebacks,
    ) {}

    /** worker 调：到时间了就问一轮。返回 null = 还没到时间；否则是这一轮新记了几条。 */
    public function scanIfDue(): ?int
    {
        // add 只在键不存在时成功：几个 worker 同时在跑也只有一个进来
        if (! Cache::add(self::DUE_KEY, 1, (int) config('docgen.auto_poll_seconds'))) {
            return null;
        }
        $deep = Cache::add(self::DEEP_KEY, 1, (int) config('docgen.auto_deep_every_seconds'));
        [$added, $ok] = $this->scan((int) config($deep ? 'docgen.auto_deep_lookback_seconds' : 'docgen.auto_lookback_seconds'));
        if ($deep && ! $ok) {
            // 大对账有一处没问到：不等下一个周期，下一轮接着做
            Cache::forget(self::DEEP_KEY);
        }

        return $added;
    }

    /**
     * 问一轮。
     *
     * @return array{0: int, 1: bool}  [新记了几条, 是不是每一处都问到了]
     */
    public function scan(int $lookbackSeconds): array
    {
        [$added, $ok] = $this->scanAuto($lookbackSeconds);
        // 同一轮里顺带问「带回写的规则的目标栏目里有哪些流程结束了」（登记回写，见 WritebackRegistrar）。
        // 它没问到也算这一轮没问全：大对账下一轮接着做。
        [, $fine] = $this->writebacks->scan($lookbackSeconds);

        return [$added, $ok && $fine];
    }

    /**
     * 自动生成的那一半：结束的流程是不是某条规则的来源单据。
     *
     * @return array{0: int, 1: bool}
     */
    private function scanAuto(int $lookbackSeconds): array
    {
        try {
            // 【跨企业】只读开了自动生成的启用规则
            $byCompany = DgRule::acrossCompanies()
                ->where('status', DgRule::STATUS_ENABLED)->whereNotNull('auto_since')
                ->get(['id', 'company_id', 'source_system_id', 'source_column_id', 'config', 'auto_since', 'updated_by'])
                ->filter(static fn (DgRule $r): bool => RuleConfig::autoEnabled($r->config) && ! RuleConfig::onSubmit($r->config)) // 「表单提交后」的由 SubmitScanner 管
                ->groupBy('company_id');
        } catch (Throwable $e) {
            Log::warning('docgen.auto.rules_failed', ['error' => $e->getMessage()]);

            return [0, false];
        }

        $added = 0;
        $ok = true;
        foreach ($byCompany as $companyId => $rules) {
            try {
                [$n, $fine] = $this->context->run((int) $companyId, fn (): array => $this->scanCompany($rules, $lookbackSeconds));
                $added += $n;
                $ok = $ok && $fine;
            } catch (Throwable $e) {
                // 一家企业出错不影响别的企业
                $ok = false;
                Log::warning('docgen.auto.scan_failed', ['company_id' => (int) $companyId, 'error' => $e->getMessage()]);
            }
        }

        return [$added, $ok];
    }

    /**
     * 一家企业的一轮（已经在这家企业的上下文里）。
     *
     * @param  Collection<int, DgRule>  $rules  这家企业开了自动生成的规则
     * @return array{0: int, 1: bool}
     */
    private function scanCompany(Collection $rules, int $lookbackSeconds): array
    {
        $added = 0;
        $ok = true;
        foreach ($rules->groupBy('source_system_id') as $systemId => $systemRules) {
            $columns = $systemRules->pluck('source_column_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
            $statuses = $systemRules->map(fn (DgRule $r): string => RuleConfig::autoOn($r->config))->unique()->values()->all();
            // 扫描没有正在操作的人：用这个系统里最近改过的那条规则的最后修改人的身份去问（企业管理员，规则就是他配的）。
            // 出站请求不能不带用户号（审计 Z-044）；没有一条规则有修改人时 finished() 不发请求、这一轮记成没问到。
            $asUserId = (int) ($systemRules->sortByDesc('id')->first(fn (DgRule $r): bool => (int) $r->updated_by > 0)?->updated_by ?? 0);
            $cursor = null;
            for ($page = 0; $page < (int) config('docgen.auto_max_pages'); $page++) {
                $result = $this->workflow->finished($asUserId, (int) $systemId, $columns, $statuses, $lookbackSeconds, $cursor);
                if ($result === null) {
                    $ok = false;
                    break;
                }
                $added += $this->record((int) $systemId, $systemRules, $result['items']);
                $cursor = $result['next'];
                if ($cursor === null) {
                    break;
                }
            }
            if ($cursor !== null && $ok) {
                // 一轮没翻完（积压太多）：下一轮接着从头看，已经记过的会跳过
                $ok = false;
            }
        }

        return [$added, $ok];
    }

    /**
     * 把一页结束的流程对到规则上，没记过的记一行。
     *
     * @param  Collection<int, DgRule>  $rules  同一个系统里的规则
     * @param  list<array{id: int, column_id: int, record_id: string, status: string, initiator_id: int, ended_ts: int}>  $instances
     */
    private function record(int $systemId, Collection $rules, array $instances): int
    {
        $wanted = [];
        foreach ($instances as $instance) {
            foreach ($rules as $rule) {
                if ((int) $rule->source_column_id !== $instance['column_id']
                    || RuleConfig::autoOn($rule->config) !== $instance['status']
                    || $rule->auto_since === null
                    // 规则启用（或打开自动生成）之前就结束的流程不补
                    || $instance['ended_ts'] < $rule->auto_since->getTimestamp()) {
                    continue;
                }
                $wanted[$rule->id.':'.$instance['id']] = [$rule, $instance];
            }
        }
        if ($wanted === []) {
            return 0;
        }

        $known = [];
        DgTrigger::query()->where('source_system_id', $systemId)
            ->whereIn('instance_id', array_values(array_unique(array_map(static fn (array $w): int => $w[1]['id'], $wanted))))
            ->get(['rule_id', 'instance_id'])
            ->each(function (DgTrigger $t) use (&$known): void {
                $known[$t->rule_id.':'.$t->instance_id] = true;
            });

        $added = 0;
        foreach ($wanted as $key => [$rule, $instance]) {
            if (isset($known[$key])) {
                continue;
            }
            try {
                DgTrigger::query()->create([
                    'rule_id' => (int) $rule->id,
                    'source_system_id' => $systemId,
                    'source_column_id' => (int) $rule->source_column_id,
                    'instance_id' => $instance['id'],
                    'source_record_id' => $instance['record_id'],
                    'flow_status' => $instance['status'],
                    'ended_at' => CarbonImmutable::createFromTimestamp($instance['ended_ts'], config('app.timezone')),
                    'initiator_id' => $instance['initiator_id'],
                    'finisher_id' => (int) ($instance['finisher_id'] ?? 0),
                    'status' => DgTrigger::STATUS_PENDING,
                ]);
                $added++;
            } catch (UniqueConstraintViolationException) {
                // 另一个 worker 刚记过
            }
        }

        return $added;
    }
}
