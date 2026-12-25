<?php

namespace App\Docgen\Auto;

use App\Docgen\Notify\DocgenNotifier;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Rules\RuleConfig;
use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgRule;
use App\Models\DgTrigger;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 「表单提交后」的第一步：隔几秒去表单服务取新的提交记录，把该触发的记进 dg_triggers。只记账，执行由 TriggerRunner 接着做。
 *
 * 不会漏：提交记录和单子在同一个事务里写；这边记着取到哪了（dg_event_cursors），停多久再起来都从那里接着取。
 *         只越过「写进去超过一分钟」的记录，免得编号小、提交得晚的那条被跳过去。
 * 不会重：dg_triggers 上「企业 + 规则 + submitted + 记录号」唯一，取到多少次都只有一行。
 * 排满了（submit_queue_max）：停在那一条，游标不越过它，前面的做完接着取。
 * 不补旧账：规则启用（auto_since）以前提交的不记。
 *
 * 【跨企业】读规则是跨企业的，读出来按企业分开，各在自己的 CompanyContext 里取、记。
 */
class SubmitScanner
{
    private const DUE_KEY = 'docgen:submit:scan';

    /** 触发行的 instance_id 是老唯一索引的一部分，提交触发没有审批实例：用记录号算一个远大于审批实例号的数，互不相撞 */
    private const INSTANCE_BASE = 4_000_000_000_000_000_000;

    private const SETTLED_SECONDS = 60;

    public function __construct(
        private readonly CompanyContext $context,
        private readonly FormsClient $forms,
    ) {}

    /** worker 调：到时间了就取一轮。返回 null = 还没到时间或总开关关着；否则是新记了几条。 */
    public function scanIfDue(): ?int
    {
        if (! Automation::running() || ! Cache::add(self::DUE_KEY, 1, (int) config('docgen.auto_poll_seconds'))) {
            return null;
        }

        return $this->scan();
    }

    public function scan(): int
    {
        if (! Automation::running()) {
            return 0;
        }
        $only = Automation::companies();
        // 【跨企业】只读开着的「提交后」规则
        $companies = DgRule::acrossCompanies()
            ->where('status', DgRule::STATUS_ENABLED)->whereNotNull('auto_since')
            ->when($only !== [], fn ($q) => $q->whereIn('company_id', $only))
            ->get(['company_id', 'config'])
            ->filter(static fn (DgRule $r): bool => RuleConfig::onSubmit($r->config))
            ->pluck('company_id')->unique();
        $added = 0;
        foreach ($companies as $companyId) {
            try {
                $added += $this->context->run((int) $companyId, fn (): int => $this->scanCompany((int) $companyId));
            } catch (Throwable $e) {
                Log::warning('docgen.submit.scan_failed', ['company_id' => (int) $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $added;
    }

    private function scanCompany(int $companyId): int
    {
        // 规则在轮到这家时才读：游标会越过「没有规则的表单」，用旧的规则清单会漏掉刚启用的
        $started = microtime(true);
        $rules = DgRule::query()->where('status', DgRule::STATUS_ENABLED)->whereNotNull('auto_since')
            ->get(['id', 'company_id', 'source_system_id', 'source_column_id', 'config', 'auto_since'])
            ->filter(static fn (DgRule $r): bool => RuleConfig::onSubmit($r->config))->values();
        if ($rules->isEmpty()) {
            return 0;
        }
        $sources = $rules->map(static fn (DgRule $r): string => $r->source_system_id.':'.$r->source_column_id)->unique()->values()->all();
        $saved = (int) DB::table('dg_event_cursors')->where('company_id', $companyId)->value('after_id');
        $cursor = $saved;
        $after = $saved;
        $settling = true;
        $added = 0;
        $limit = 200;
        for ($page = 0; $page < (int) config('docgen.auto_max_pages'); $page++) {
            $result = $this->forms->recordEvents($sources, $after, $limit);
            if ($result === null) {
                break;
            }
            if (! $result['enabled']) {
                // 表单服务那边关着：期间的提交没有记录，补不回来，记下来告诉管理员
                GapLog::open($companyId);
                break;
            }
            if ($page === 0) {
                GapLog::close($companyId);
            }
            [$n, $stopAt] = $this->record($rules, $result['items']);
            $added += $n;
            foreach ($result['items'] as $item) {
                if ($item['id'] === $stopAt) {
                    break;
                }
                $after = $item['id'];
                $settling = $settling && $item['created_ts'] <= $result['now_ts'] - self::SETTLED_SECONDS;
                if ($settling) {
                    $cursor = $item['id'];
                }
            }
            $last = $stopAt !== null || count($result['items']) < $limit;
            if ($stopAt === null && $last && $result['settled_id'] !== null && microtime(true) - $started < self::SETTLED_SECONDS / 2) {
                // 后面没有要的了：别的表单的记录也一起越过去，不然每一轮都要从老地方翻起
                $cursor = max($cursor, $result['settled_id']);
            }
            if ($cursor > $saved) {
                // 先记好触发、再往前挪；中途断了下次多看几条，不会少
                DB::table('dg_event_cursors')->upsert(
                    [['company_id' => $companyId, 'after_id' => $cursor, 'created_at' => now(), 'updated_at' => now()]],
                    ['company_id'], ['after_id', 'updated_at'],
                );
                $saved = $cursor;
            }
            if ($last) {
                break;
            }
        }

        return $added;
    }

    /**
     * @param  Collection<int, DgRule>  $rules
     * @param  list<array{id: int, system_id: int, column_id: int, record_id: string, source: string, actor_id: int, occurred_ts: int, created_ts: int}>  $items
     * @return array{0: int, 1: int|null}  [新记了几条, 排满了停在哪一条提交记录（它和后面的都还没记全）]
     */
    private function record(Collection $rules, array $items): array
    {
        $wanted = [];
        foreach ($items as $item) {
            foreach ($rules as $rule) {
                if ((int) $rule->source_system_id === $item['system_id'] && (int) $rule->source_column_id === $item['column_id']
                    && $item['occurred_ts'] >= $rule->auto_since->getTimestamp()) {
                    $wanted[$rule->id.':'.$item['record_id']] = [$rule, $item];
                }
            }
        }
        if ($wanted === []) {
            return [0, null];
        }
        $known = DgTrigger::query()->where('kind', DgTrigger::KIND_SUBMITTED)
            ->whereIn('event_key', array_values(array_unique(array_map(static fn (array $w): string => $w[1]['record_id'], $wanted))))
            ->get(['rule_id', 'event_key'])->mapWithKeys(static fn (DgTrigger $t): array => [$t->rule_id.':'.$t->event_key => true])->all();
        $added = 0;
        $waiting = null;
        foreach (array_diff_key($wanted, $known) as [$rule, $item]) {
            $waiting ??= self::waiting();
            [$code, $reason] = $this->blocked($rule, $item);
            if ($code === null && $waiting >= (int) config('docgen.submit_queue_max')) {
                return [$added, $item['id']];
            }
            $row = [
                'rule_id' => (int) $rule->id,
                'source_system_id' => $item['system_id'],
                'source_column_id' => $item['column_id'],
                'source_record_id' => $item['record_id'],
                'kind' => DgTrigger::KIND_SUBMITTED,
                'event_key' => $item['record_id'],
                'source' => $item['source'],
                'flow_status' => RuleConfig::ON_SUBMITTED,
                'ended_at' => CarbonImmutable::createFromTimestamp($item['occurred_ts'], config('app.timezone')),
                'initiator_id' => $item['actor_id'],
                'status' => $code === null ? DgTrigger::STATUS_PENDING : DgTrigger::STATUS_FAILED,
                'reason' => $reason,
                'reason_code' => $code,
                'stage' => DgTrigger::STAGE_GENERATE,
            ];
            if (($trigger = $this->add($row)) === null) {
                continue;
            }
            $added++;
            if ($code === null) {
                $waiting++;
            } else {
                DocgenNotifier::blocked($trigger, $code, (string) $reason);
            }
        }

        return [$added, null];
    }

    /**
     * 记一行；这张单对这条规则已经记过了返回 null。
     * instance_id 是用记录号算出来的，极少数时候两张不同的单会算出同一个数：换一个数再记，不能当成记过了。
     *
     * @param  array<string, mixed>  $row
     */
    private function add(array $row): ?DgTrigger
    {
        for ($salt = 0; $salt < 5; $salt++) {
            $seed = $row['source_system_id'].'|'.$row['source_record_id'].($salt > 0 ? '|'.$salt : '');
            try {
                return DgTrigger::query()->create($row + ['instance_id' => self::INSTANCE_BASE + (int) hexdec(substr(sha1($seed), 0, 12))]);
            } catch (UniqueConstraintViolationException) {
                if (DgTrigger::query()->where('rule_id', $row['rule_id'])->where('kind', $row['kind'])->where('event_key', $row['event_key'])->exists()) {
                    return null;   // 另一个 worker 刚记过
                }
            }
        }
        Log::error('docgen.submit.not_recorded', ['rule_id' => $row['rule_id'], 'record_id' => $row['source_record_id']]);

        return null;
    }

    /** 本企业「提交后」的触发正排着多少条（等处理的 + 任务没做完的） */
    public static function waiting(): int
    {
        return DgTrigger::query()->whereIn('status', [DgTrigger::STATUS_PENDING, DgTrigger::STATUS_QUEUED])->where('kind', DgTrigger::KIND_SUBMITTED)->count();
    }

    /**
     * 这一张要不要拦下来不执行。拦下来的也留一行，写明原因，管理员能重试。
     *
     * @param  array{source: string, occurred_ts: int}  $item
     * @return array{0: string|null, 1: string|null}
     */
    private function blocked(DgRule $rule, array $item): array
    {
        if ($item['source'] === 'share') {
            $max = (int) config('docgen.share_hourly_max');
            $at = static fn (int $ts): CarbonImmutable => CarbonImmutable::createFromTimestamp($ts, config('app.timezone'));
            $count = DgTrigger::query()->where('rule_id', $rule->id)->where('source', 'share')->whereNull('reason_code')
                ->where('ended_at', '>', $at($item['occurred_ts'] - 3600))->where('ended_at', '<=', $at($item['occurred_ts']))->count();
            if ($count >= $max) {
                return [DgTrigger::CODE_SHARE_RATE, "公开分享链接提交得太密：一条规则一小时最多由分享链接触发 {$max} 次，这一张没有执行。单子已经收到了，确认不是有人乱填以后可以点重试"];
            }
        }

        return [null, null];
    }
}
