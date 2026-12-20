<?php

namespace App\Docgen\Writeback;

use App\Docgen\Platform\WorkflowClient;
use App\Docgen\Rules\RuleConfig;
use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgLink;
use App\Models\DgRule;
use App\Models\DgWriteback;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 回写的第一步：登记「有一次回写要做」（dg_writebacks 里记一行）。只记账，不写；写由 WritebackRunner 接着做。
 *
 * 两个来处：
 *   generated            目标单据生成出来了。JobRunner 建单成功、记关系的那一步在同一个事务里调 generated()，
 *                        关系在、这一行就在，不会只记了一半。
 *   approved / rejected  目标单据的流程结束了。和自动生成一样靠问审批服务「最近结束的流程」（scan()，
 *                        TriggerScanner 每一轮顺带调），审批服务不用改。只认「按这条规则生成出来的」目标单据
 *                        （关系表里有这条规则到这张单据的有效关系）：别人手工建的、别的规则生成的不算。
 *
 * 不会重：dg_writebacks 上「企业 + 规则 + 回写标识 + 事件 + 目标单据」唯一。
 * 不补旧账：规则的 writeback_since（启用、加上这类回写的时刻）之前结束的流程不记。
 *
 * 【跨企业】scan() 读规则是跨企业的（只读：企业号、目标栏目、回写设置、writeback_since），
 * 读出来按企业分开，每家企业在自己的 CompanyContext 里问、在自己名下记。
 */
class WritebackRegistrar
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly WorkflowClient $workflow,
    ) {}

    /**
     * 目标单据生成出来了：规则里「生成出来时」的回写各登记一行。已经在这家企业的上下文里。
     *
     * @param  array<string, mixed>  $rule  生成任务里存的规则快照
     */
    public static function generated(array $rule, string $dstRecordId): int
    {
        $added = 0;
        foreach (RuleConfig::writebacks(is_array($rule['config'] ?? null) ? $rule['config'] : null) as $w) {
            if ($w['on'] !== RuleConfig::ON_GENERATED) {
                continue;
            }
            $added += self::record((int) $rule['id'], $w['key'], RuleConfig::ON_GENERATED,
                (int) $rule['target_system_id'], (int) $rule['target_column_id'], $dstRecordId, 0, CarbonImmutable::now()) ? 1 : 0;
        }

        return $added;
    }

    /**
     * 问一轮「带回写的规则的目标栏目里，最近有哪些流程结束了」。
     *
     * @return array{0: int, 1: bool}  [新记了几条, 是不是每一处都问到了]
     */
    public function scan(int $lookbackSeconds): array
    {
        try {
            // 【跨企业】只读带「流程通过 / 被拒绝时」回写的启用规则
            $byCompany = DgRule::acrossCompanies()
                ->where('status', DgRule::STATUS_ENABLED)->whereNotNull('writeback_since')
                ->get(['id', 'company_id', 'target_system_id', 'target_column_id', 'config', 'writeback_since', 'updated_by'])
                ->filter(static fn (DgRule $r): bool => RuleConfig::flowWritebacks($r->config) !== [])
                ->groupBy('company_id');
        } catch (Throwable $e) {
            Log::warning('docgen.writeback.rules_failed', ['error' => $e->getMessage()]);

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
                Log::warning('docgen.writeback.scan_failed', ['company_id' => (int) $companyId, 'error' => $e->getMessage()]);
            }
        }

        return [$added, $ok];
    }

    /**
     * @param  Collection<int, DgRule>  $rules  这家企业带流程回写的规则
     * @return array{0: int, 1: bool}
     */
    private function scanCompany(Collection $rules, int $lookbackSeconds): array
    {
        $added = 0;
        $ok = true;
        foreach ($rules->groupBy('target_system_id') as $systemId => $systemRules) {
            $columns = $systemRules->pluck('target_column_id')->map(fn ($v) => (int) $v)->unique()->values()->all();
            $statuses = [];
            foreach ($systemRules as $rule) {
                foreach (RuleConfig::writebacks($rule->config) as $w) {
                    if ($w['on'] !== RuleConfig::ON_GENERATED) {
                        $statuses[$w['on']] = true;
                    }
                }
            }
            // 出站请求不能不带用户号（审计 Z-044）：和 TriggerScanner 一样，用这个系统里最近改过的那条规则的最后修改人去问
            $asUserId = (int) ($systemRules->sortByDesc('id')->first(fn (DgRule $r): bool => (int) $r->updated_by > 0)?->updated_by ?? 0);
            $cursor = null;
            for ($page = 0; $page < (int) config('docgen.auto_max_pages'); $page++) {
                $result = $this->workflow->finished($asUserId, (int) $systemId, $columns, array_keys($statuses), $lookbackSeconds, $cursor);
                if ($result === null) {
                    $ok = false;
                    break;
                }
                $added += $this->recordPage((int) $systemId, $systemRules, $result['items']);
                $cursor = $result['next'];
                if ($cursor === null) {
                    break;
                }
            }
            if ($cursor !== null && $ok) {
                // 一轮没翻完：下一轮接着从头看，已经记过的会跳过
                $ok = false;
            }
        }

        return [$added, $ok];
    }

    /**
     * 把一页结束的流程对到规则的回写上，没记过的记一行。
     *
     * @param  Collection<int, DgRule>  $rules  目标栏目在同一个系统里的规则
     * @param  list<array{id: int, column_id: int, record_id: string, status: string, ended_ts: int}>  $instances
     */
    private function recordPage(int $systemId, Collection $rules, array $instances): int
    {
        $wanted = [];
        foreach ($instances as $instance) {
            foreach ($rules as $rule) {
                if ((int) $rule->target_column_id !== $instance['column_id']
                    || $rule->writeback_since === null
                    // 规则启用（或加上这类回写）之前就结束的流程不补
                    || $instance['ended_ts'] < $rule->writeback_since->getTimestamp()) {
                    continue;
                }
                foreach (RuleConfig::writebacks($rule->config) as $w) {
                    if ($w['on'] === $instance['status']) {
                        $wanted[] = [$rule, $w['key'], $instance];
                    }
                }
            }
        }
        if ($wanted === []) {
            return 0;
        }
        $ruleIds = array_values(array_unique(array_map(static fn (array $w): int => (int) $w[0]->id, $wanted)));
        $recordIds = array_values(array_unique(array_map(static fn (array $w): string => $w[2]['record_id'], $wanted)));

        // 只认按这条规则生成出来的目标单据
        $made = [];
        DgLink::query()->whereIn('rule_id', $ruleIds)->whereIn('dst_column_id', $rules->pluck('target_column_id')->unique()->values()->all())
            ->whereIn('dst_record_id', $recordIds)->where('dst_system_id', $systemId)->where('status', DgLink::STATUS_ACTIVE)
            ->get(['rule_id', 'dst_record_id'])
            ->each(function (DgLink $link) use (&$made): void {
                $made[$link->rule_id.':'.$link->dst_record_id] = true;
            });
        if ($made === []) {
            return 0;
        }
        $known = [];
        DgWriteback::query()->whereIn('rule_id', $ruleIds)->whereIn('dst_record_id', $recordIds)
            ->whereIn('event', [RuleConfig::ON_APPROVED, RuleConfig::ON_REJECTED])
            ->get(['rule_id', 'wb_key', 'event', 'dst_record_id'])
            ->each(function (DgWriteback $w) use (&$known): void {
                $known[$w->rule_id.':'.$w->wb_key.':'.$w->event.':'.$w->dst_record_id] = true;
            });

        $added = 0;
        foreach ($wanted as [$rule, $key, $instance]) {
            if (! isset($made[$rule->id.':'.$instance['record_id']])
                || isset($known[$rule->id.':'.$key.':'.$instance['status'].':'.$instance['record_id']])) {
                continue;
            }
            $known[$rule->id.':'.$key.':'.$instance['status'].':'.$instance['record_id']] = true;
            $added += self::record((int) $rule->id, $key, $instance['status'], $systemId, (int) $rule->target_column_id,
                $instance['record_id'], $instance['id'], CarbonImmutable::createFromTimestamp($instance['ended_ts'], config('app.timezone'))) ? 1 : 0;
        }

        return $added;
    }

    private static function record(int $ruleId, string $key, string $event, int $systemId, int $columnId, string $recordId, int $instanceId, CarbonImmutable $at): bool
    {
        $same = ['rule_id' => $ruleId, 'wb_key' => $key, 'event' => $event, 'dst_record_id' => $recordId];
        // 先看一眼再记：在事务里（建单成功记关系那一步）撞唯一键，有的数据库会把整个事务作废
        if (DgWriteback::query()->where($same)->exists()) {
            return false;
        }
        try {
            DgWriteback::query()->create($same + [
                'dst_system_id' => $systemId,
                'dst_column_id' => $columnId,
                'instance_id' => $instanceId,
                'event_at' => $at,
                'status' => DgWriteback::STATUS_PENDING,
            ]);

            return true;
        } catch (UniqueConstraintViolationException) {
            // 另一个 worker 刚记过
            return false;
        }
    }
}
