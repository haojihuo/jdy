<?php

namespace App\Docgen\Merge;

use App\Docgen\Auto\Turns;
use App\Docgen\Generate\RecordChecks;
use App\Docgen\Generate\ValueMapper;
use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormAccess;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\RuleConfig;
use App\Docgen\Tenancy\CompanyContext;
use App\Docgen\Writeback\AfterWriteback;
use App\Models\DgFollow;
use App\Models\DgLink;
use App\Models\DgRule;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 跟随来源：并单出来的目标单据，按来源单据现在的内容把对应的行更新一遍，再重算主表里只读的汇总数。
 *
 * 三个来处，做的是同一件事（apply）：
 *   writeback  来源单据被回写了（AfterWriteback 登记的），worker 认领了做；
 *   manual     有人在目标单据的「关联单据」里点了「按来源更新」，当场做；
 *   create     并单刚建成，把只读的汇总数补上（建单时服务端不收只读字段的值）。当场没写成的由 worker 补。
 *
 * 怎么认行：靠「来源标识列」里存的来源记录号。子表的行没有固定编号（页面整表保存是先删后插），
 * 但这一列的值跟着行走——人在页面上改过别的列、调过先后，照样认得出；这一行被人删了就认不出来，
 * 关系上记一笔（row_state = gone），以后不再跟（手工点「按来源更新」时会再看一眼，行回来了就接着跟）。
 *
 * 只动规则对应出来的那几列：序号、备注这些手填的列不碰；来源标识列也不碰。
 * 不跟的情况：停止条件成立（比如台账状态 = 已封账）、规则停用了、规则关掉了跟随。
 *
 * 一次更新的结局：done 更新了（含本来就一样）/ skipped 不用更新 / failed 没成，要人看（能重试）/
 * 留在 pending 过一会儿再试（暂时问不到平台）。重做是安全的：写的是「把这几格设成这几个值」。
 *
 * 读单据、取定义都用规则最后保存人（管理员）的身份，和生成、回写一样。
 */
class FollowRunner
{
    public const DONE = 'done';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public const LATER = 'later';

    public function __construct(
        private readonly CompanyContext $context,
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly ValueMapper $mapper,
        private readonly RecordChecks $checks,
        private readonly MergeBuilder $builder,
    ) {}

    /**
     * 认领一条等处理的。
     * 【跨企业】只取编号和企业号，取到以后立刻进入那家企业的上下文（run）。
     */
    public function claim(): ?DgFollow
    {
        $before = now()->subSeconds((int) config('docgen.follow_retry_seconds'));

        // 企业之间轮流：一家积压很多时，别家不用等它做完
        $row = Turns::claim(static fn (): Builder => DgFollow::acrossCompanies()->where('status', DgFollow::STATUS_PENDING)
            ->where(static fn ($q) => $q->whereNull('locked_at')->orWhere('locked_at', '<', $before)), 'follow');

        return $row instanceof DgFollow ? $row : null;
    }

    public function run(DgFollow $follow): void
    {
        $this->context->run((int) $follow->company_id, function () use ($follow): void {
            try {
                $this->process($follow);
            } catch (Throwable $e) {
                Log::error('docgen.follow.crashed', ['company_id' => $follow->company_id, 'follow_id' => $follow->id, 'error' => $e->getMessage()]);
                $this->later($follow, '处理时出错，稍后再试');
            }
        });
    }

    /** 做一条登记在案的更新，把结局记回去。已经在这家企业的上下文里 */
    public function process(DgFollow $follow): void
    {
        $rule = DgRule::query()->find($follow->rule_id);
        $merge = $rule === null ? null : RuleConfig::merge($rule->config);
        if ($rule === null || $rule->split_mode !== DgRule::SPLIT_GROUP || $merge === null) {
            $this->finish($follow, self::SKIPPED, '规则已经删除，或者不再是合并的规则，没有更新');

            return;
        }
        if ($rule->status !== DgRule::STATUS_ENABLED) {
            $this->finish($follow, self::SKIPPED, '规则已经停用，没有更新');

            return;
        }
        if (($shut = app(\App\Docgen\Platform\ShutSystems::class)->why((int) $rule->updated_by, [(int) $rule->source_system_id => '来源', (int) $rule->target_system_id => '目标'])) !== null) { // jdy2-close: follow
            $this->finish($follow, self::SKIPPED, $shut['message']);

            return;
        }
        if (\App\Release\CompanyFrozen::why((int) $follow->company_id) !== null) { // jdy2-freeze: follow
            $this->finish($follow, self::SKIPPED, '企业已冻结，没有更新');

            return;
        }
        $origin = (string) $follow->origin;
        if ($origin === DgFollow::ORIGIN_WRITEBACK && ! $merge['follow']['enabled']) {
            $this->finish($follow, self::SKIPPED, '规则关掉了「跟随来源」，没有更新');

            return;
        }
        $done = $this->apply($rule, $merge, (string) $follow->dst_record_id,
            $follow->src_record_id !== '' ? (string) $follow->src_record_id : null, $origin);
        if ($done['title'] !== '') {
            $follow->record_title = mb_substr($done['title'], 0, 60);
        }
        if ($done['outcome'] === self::LATER) {
            $this->later($follow, $done['reason']);

            return;
        }
        $follow->result = $done['result'];
        $this->finish($follow, $done['outcome'], $done['reason']);
    }

    /**
     * 有人点了「按来源更新」：当场做，留一条记录。调用方已经核过他能改这张单据。
     *
     * @return array{outcome: string, reason: string, result: array<string, mixed>|null, title: string}
     */
    public function manual(DgRule $rule, array $merge, string $dstRecordId, int $userId): array
    {
        $follow = DgFollow::query()->create([
            'rule_id' => (int) $rule->id,
            'dst_system_id' => (int) $rule->target_system_id,
            'dst_column_id' => (int) $rule->target_column_id,
            'dst_record_id' => $dstRecordId,
            'src_record_id' => '',
            'origin' => DgFollow::ORIGIN_MANUAL,
            'requested_by' => $userId,
            'status' => DgFollow::STATUS_PENDING,
            'locked_at' => now(),   // 当场做，不让 worker 同时认领
        ]);
        try {
            $done = $this->apply($rule, $merge, $dstRecordId, null, DgFollow::ORIGIN_MANUAL);
        } catch (Throwable $e) {
            Log::error('docgen.follow.manual_failed', ['company_id' => $this->context->id(), 'follow_id' => $follow->id, 'error' => $e->getMessage()]);
            $done = ['outcome' => self::FAILED, 'reason' => '更新时出错，请稍后再试', 'result' => null, 'title' => ''];
        }
        if ($done['title'] !== '') {
            $follow->record_title = mb_substr($done['title'], 0, 60);
        }
        $follow->result = $done['result'];
        // 手工点的不留给 worker 重试：暂时问不到平台就算这一次没成，人可以再点
        $this->finish($follow, $done['outcome'] === self::LATER ? self::FAILED : $done['outcome'], $done['reason']);

        return $done;
    }

    /**
     * 并单刚建成：把只读的汇总数写到新单据上。当场没写成就登记一条，worker 接着补（对着真的行重算）。
     * 已经在这家企业的上下文里。
     *
     * @param  array<string, mixed>  $rule  生成任务里存的规则快照
     * @param  array<string, mixed>  $late  字段 code => 值（生成时按要写进去的行算好的）
     */
    public function afterCreated(array $rule, string $dstRecordId, array $late): void
    {
        if ($late === []) {
            return;
        }
        $written = $this->forms->internalWrite(
            (int) $rule['target_system_id'], (int) $rule['target_column_id'], (int) $rule['target_definition_id'], $dstRecordId, $late,
        );
        if ($written['outcome'] === FormsClient::WRITTEN || $written['outcome'] === FormsClient::GONE) {
            return;
        }
        AfterWriteback::enqueue((int) $rule['id'], (int) $rule['target_system_id'], (int) $rule['target_column_id'], $dstRecordId, '', DgFollow::ORIGIN_CREATE);
    }

    /**
     * 这张目标单据现在能不能「按来源更新」：不能的话返回原因（给按钮旁边显示），能返回 null。只读，不改任何东西。
     *
     * @param  array<string, mixed>  $rootValues  目标单据的主表值
     */
    public function blocked(array $merge, FieldCatalog $dst, array $rootValues): ?string
    {
        return $this->stopped($merge, $dst, $rootValues) ? $this->stopReason($merge, $dst) : null;
    }

    /**
     * 按来源把一张目标单据更新一遍。
     *
     * @param  array<string, mixed>  $merge  RuleConfig::merge() 的结果
     * @param  string|null  $onlySource  只更新这一条来源对应的行；null = 每一条都看
     * @param  string  $origin  writeback / manual / create（create 只重算汇总数，不看停止条件）
     * @return array{outcome: string, reason: string, result: array<string, mixed>|null, title: string}
     */
    public function apply(DgRule $rule, array $merge, string $dstRecordId, ?string $onlySource, string $origin): array
    {
        $out = static fn (string $outcome, string $reason, ?array $result = null, string $title = ''): array => [
            'outcome' => $outcome, 'reason' => $reason, 'result' => $result, 'title' => $title,
        ];
        $admin = (int) $rule->updated_by;
        $dstSystem = (int) $rule->target_system_id;
        $dstColumn = (int) $rule->target_column_id;

        $dst = $this->catalog($admin, $dstSystem, $dstColumn);
        if ($dst === null) {
            return $out(self::LATER, '读不到目标表单现在的定义（没有发布，或者规则的保存人已经没有它的设计权限）');
        }
        $catalog = $dst['catalog'];
        $keyField = $catalog->get($merge['key']);
        if (! $catalog->isSubform($merge['subform']) || $keyField === null || ! $catalog->isColumnOf($merge['subform'], $merge['key']) || $catalog->pick($merge['key']) === null) {
            return $out(self::FAILED, '目标表单改过了，规则里合并用的子表或来源标识列已经不在；请管理员重新保存规则');
        }
        try {
            $detail = $this->forms->detail($admin, $dstSystem, $dst['definition_id'], $dstRecordId, FormAccess::system());
        } catch (Throwable) {
            return $out(self::LATER, '表单服务暂时不可用');
        }
        if ($detail === null) {
            return $out(self::SKIPPED, '这张单据已经不存在（被删除了），没有更新');
        }
        $root = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [];
        $title = $catalog->recordTitle($root);
        $totalsOnly = $origin === DgFollow::ORIGIN_CREATE;
        if (! $totalsOnly && $this->stopped($merge, $catalog, $root)) {
            return $out(self::SKIPPED, $this->stopReason($merge, $catalog).'，没有更新', null, $title);
        }

        // 这张单据里按这条规则并进来的来源
        $rows = [];
        $report = [];
        $failed = '';
        $links = collect();
        if (! $totalsOnly) {
            $links = DgLink::query()->where('rule_id', $rule->id)->where('dst_system_id', $dstSystem)->where('dst_column_id', $dstColumn)
                ->where('dst_record_id', $dstRecordId)->where('status', DgLink::STATUS_ACTIVE)->whereNotNull('group_key')
                ->when($onlySource !== null, fn ($q) => $q->where('src_record_id', $onlySource))
                // 行被删了的平时不再看；人点「按来源更新」时再看一眼
                ->when($origin !== DgFollow::ORIGIN_MANUAL, fn ($q) => $q->whereNull('row_state'))
                ->orderBy('id')->limit(500)->get()->unique('src_record_id')->values();
            if ($links->isEmpty()) {
                return $out(self::SKIPPED, $onlySource !== null
                    ? '这条来源记录在这张单据里的那一行已经不跟了（行被删了，或者关系作废了），没有更新'
                    : '这张单据里没有按这条规则并进来的记录，没有更新', null, $title);
            }
            $src = $this->catalog($admin, (int) $rule->source_system_id, (int) $rule->source_column_id);
            if ($src === null) {
                return $out(self::LATER, '读不到来源表单现在的定义（没有发布，或者规则的保存人已经没有它的设计权限）', null, $title);
            }
            foreach ($links as $link) {
                $sourceId = (string) $link->src_record_id;
                try {
                    $source = $this->forms->detail($admin, (int) $rule->source_system_id, $src['definition_id'], $sourceId, FormAccess::system());
                } catch (Throwable) {
                    return $out(self::LATER, '表单服务暂时不可用', null, $title);
                }
                if ($source === null) {
                    // 来源单据删了：它那一行留着原样
                    $report[$sourceId] = ['record_id' => $sourceId, 'title' => '', 'state' => 'source_gone', 'changed' => []];

                    continue;
                }
                $sourceRoot = is_array($source['root_values'] ?? null) ? $source['root_values'] : [];
                $sourceTitle = $src['catalog']->recordTitle($sourceRoot);
                $cells = $this->builder->cells($merge, $src['catalog'], $catalog, $sourceRoot);
                if ($cells['problems'] !== []) {
                    // 这一条来源现在的内容填不进目标的列（选项对不上、超长……）：这一行不动，别的行照常
                    $report[$sourceId] = ['record_id' => $sourceId, 'title' => $sourceTitle, 'state' => 'problem', 'changed' => [], 'note' => $cells['problems'][0]];
                    $failed = $failed !== '' ? $failed : ($sourceTitle !== '' ? "「{$sourceTitle}」：" : '').$cells['problems'][0];

                    continue;
                }
                $report[$sourceId] = ['record_id' => $sourceId, 'title' => $sourceTitle, 'state' => 'same', 'changed' => []];
                if ($cells['values'] !== []) {
                    $rows[] = ['key' => $sourceId, 'set' => $cells['values']];
                }
            }
        }

        // 改行（没有要改的也调：顺带把这张子表现在的每一行读回来，好重算汇总数）
        $written = $this->forms->internalRows($dstSystem, $dstColumn, $dst['definition_id'], $dstRecordId, $merge['subform'], $keyField['code'], $rows);
        if ($written['outcome'] === FormsClient::GONE) {
            return $out(self::SKIPPED, '这张单据已经不存在（被删除了），没有更新', null, $title);
        }
        if ($written['outcome'] === FormsClient::RETRY) {
            return $out(self::LATER, $written['message'], null, $title);
        }
        if ($written['outcome'] !== FormsClient::WRITTEN) {
            return $out(self::FAILED, $written['message'], null, $title);
        }
        $labels = [];
        foreach ($catalog->columnsOf($merge['subform']) as $col) {
            $labels[$col['code']] = $col['label'];
        }
        foreach ($written['rows'] as $row) {
            $sourceId = $row['key'];
            if (! isset($report[$sourceId])) {
                continue;
            }
            if ($row['matched'] === 0) {
                $report[$sourceId]['state'] = 'row_gone';
            } elseif ($row['changed'] !== []) {
                $report[$sourceId]['state'] = 'updated';
                $report[$sourceId]['changed'] = array_values(array_map(static fn (string $code): string => $labels[$code] ?? $code, $row['changed']));
            }
        }
        // 行在不在，记到关系上：不在了以后不再跟；又在了（人把它加回来了）接着跟
        foreach ($links as $link) {
            $state = $report[(string) $link->src_record_id]['state'] ?? '';
            if ($state === 'row_gone' && $link->row_state !== DgLink::ROW_GONE) {
                DgLink::query()->whereKey($link->id)->update(['row_state' => DgLink::ROW_GONE, 'updated_at' => now()]);
            } elseif (in_array($state, ['same', 'updated'], true) && $link->row_state === DgLink::ROW_GONE) {
                DgLink::query()->whereKey($link->id)->update(['row_state' => null, 'updated_at' => now()]);
            }
        }

        // 主表里只读的汇总数：对着子表现在的每一行重算（人手工加的行、删的行都算在内）
        $set = [];
        $totalLabels = [];
        foreach ($this->builder->totals($merge, $catalog, $written['lines']) as $t) {
            if (! $t['locked']) {
                continue;   // 不是只读的汇总字段只在生成时算一次，之后归人管
            }
            if ($t['problem'] !== null || $catalog->writebackProblem($t['target']) !== null) {
                $failed = $failed !== '' ? $failed : ($t['problem'] ?? "目标表单改过了：汇总数「{$t['label']}」".$catalog->writebackProblem($t['target']));

                continue;
            }
            $set[$t['code']] = $t['value'];
            $totalLabels[$t['code']] = $t['label'];
        }
        $changedTotals = [];
        if ($set !== []) {
            $header = $this->forms->internalWrite($dstSystem, $dstColumn, $dst['definition_id'], $dstRecordId, $set);
            if ($header['outcome'] === FormsClient::RETRY) {
                return $out(self::LATER, $header['message'], null, $title);
            }
            if ($header['outcome'] === FormsClient::GONE) {
                return $out(self::SKIPPED, '这张单据已经不存在（被删除了），没有更新', null, $title);
            }
            if ($header['outcome'] !== FormsClient::WRITTEN) {
                $failed = $failed !== '' ? $failed : $header['message'];
            } else {
                foreach ($header['changed'] as $code) {
                    $changedTotals[] = ['label' => $totalLabels[$code] ?? $code, 'value' => $set[$code] ?? null];
                }
            }
        }

        $result = ['rows' => array_values($report), 'totals' => $changedTotals];

        return $failed !== ''
            ? $out(self::FAILED, $failed, $result, $title)
            : $out(self::DONE, '', $result, $title);
    }

    /** 停止条件成不成立。没配停止条件 = 永远不停 */
    private function stopped(array $merge, FieldCatalog $dst, array $rootValues): bool
    {
        $stop = $merge['follow']['stop'];

        return $stop !== [] && $this->checks->conditionsMet($stop, $dst, $rootValues);
    }

    /** 给人看的「为什么不跟了」：把停止条件念出来（比如：「台账状态」是「已封账」，不再按来源更新） */
    private function stopReason(array $merge, FieldCatalog $dst): string
    {
        $parts = [];
        foreach ($merge['follow']['stop'] as $c) {
            $label = $dst->get($c['field'])['label'] ?? '';
            $parts[] = match ($c['op']) {
                'eq' => "「{$label}」是「{$c['value']}」",
                'ne' => "「{$label}」不是「{$c['value']}」",
                'empty' => "「{$label}」空着",
                'not_empty' => "「{$label}」填了",
                default => "「{$label}」满足了停止条件",
            };
        }

        return ($parts === [] ? '已经满足停止条件' : implode('、', $parts)).'，不再按来源更新';
    }

    /**
     * 一个栏目现在发布的表单：定义号 + 字段目录。读不到返回 null。
     *
     * @return array{definition_id: int, catalog: FieldCatalog}|null
     */
    private function catalog(int $adminUserId, int $systemId, int $columnId): ?array
    {
        $definitionId = $this->company->publishedDefinitionId($adminUserId, $systemId, $columnId);
        $schema = $definitionId === null ? null : $this->forms->fieldSchema($adminUserId, $systemId, $definitionId);

        return $schema === null ? null : ['definition_id' => (int) $definitionId, 'catalog' => new FieldCatalog($schema)];
    }

    private function finish(DgFollow $follow, string $status, ?string $reason): void
    {
        $follow->forceFill([
            'status' => $status,
            'reason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, 480) : null,
            'locked_at' => null,
        ])->save();
    }

    /** 这一回没做成（问不到平台）：留在 pending，过一会儿再试；试太多次就不试了 */
    private function later(DgFollow $follow, string $message): void
    {
        $tries = (int) $follow->tries + 1;
        if ($tries >= (int) config('docgen.follow_max_tries')) {
            $follow->forceFill(['tries' => $tries])->save();
            $this->finish($follow, self::FAILED, ($message !== '' ? $message : '暂时处理不了').'；试了 '.$tries.' 次都没成，可以稍后点重试');

            return;
        }
        // locked_at 留着当「上次试的时间」，claim() 过 follow_retry_seconds 才会再认领
        $follow->forceFill([
            'tries' => $tries,
            'reason' => $message !== '' ? mb_substr($message, 0, 480) : null,
            'locked_at' => now(),
        ])->save();
    }
}
