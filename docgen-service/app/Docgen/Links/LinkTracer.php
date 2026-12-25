<?php

namespace App\Docgen\Links;

use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormAccess;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Platform\WorkflowClient;
use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgLink;
use App\Models\DgRule;
use App\Models\DgTrigger;
use Illuminate\Support\Collection;

/**
 * 上查下查：一条记录是从哪几张单据生成来的（上游）、又生成了哪几张（下游）。一次只查一层。
 * 顺带给出从这条记录自动生成、发通知没成、还没处理的。
 *
 * 看得到什么完全跟着这个人在平台里的权限走：
 *   - 他得先看得到这条记录本身，否则什么都不给（和「没有关联单据」回得一样，不透露有没有）。
 *     「看得到」有两种：表单的数据权限让他看；或者他是这条记录某个审批实例的参与人
 *     （从审批中心的详情页进来时带审批实例号，平台本来就让他在那里看这张单据）。
 *   - 关联的每一张，逐张用他的表单数据权限去表单服务问；看不到的只算个数，不给编号、名称。
 *     审批参与人的身份只用来认「这条记录本身」，不会因此多看到上游、下游的单据。
 */
class LinkTracer
{
    public function __construct(
        private readonly CompanyClient $company,
        private readonly FormsClient $forms,
        private readonly WorkflowClient $workflow,
    ) {}

    /**
     * @param  int  $approvalInstanceId  从审批详情页进来时的审批实例号；别处是 0
     * @return array{up: list<array<string, mixed>>, down: list<array<string, mixed>>, hidden: int, failed: list<array{rule_id: int, trigger_id: int, rule_name: string, message: string}>}
     *                                                                                                failed：从这张单自动生成、发通知没成，还没处理的
     */
    public function trace(int $userId, int $systemId, int $columnId, string $recordId, int $approvalInstanceId = 0): array
    {
        $empty = ['up' => [], 'down' => [], 'hidden' => 0, 'failed' => []];
        if ($systemId <= 0 || $columnId <= 0 || ! $this->forms->isRecordId($recordId)) {
            return $empty;
        }
        $limit = (int) config('docgen.links_per_level');
        // 并单的占位（目标单据还没建出来，dst_record_id 是空的）不算关系
        $down = DgLink::query()->where('src_system_id', $systemId)->where('src_column_id', $columnId)
            ->where('src_record_id', $recordId)->where('status', '!=', DgLink::STATUS_PENDING)->orderBy('id')->limit($limit)->get();
        $up = DgLink::query()->where('dst_system_id', $systemId)->where('dst_column_id', $columnId)
            ->where('dst_record_id', $recordId)->where('status', '!=', DgLink::STATUS_PENDING)->orderBy('id')->limit($limit)->get();
        $failed = $this->failed($systemId, $columnId, $recordId, $down);
        if ($down->isEmpty() && $up->isEmpty() && $failed === []) {
            return $empty;
        }

        $rules = DgRule::withTrashed()->whereIn('id', $down->pluck('rule_id')->merge($up->pluck('rule_id'))->unique()->all())
            ->get()->keyBy('id');

        // 先确认他看得到这条记录本身
        $anchorDefinition = $up->isNotEmpty()
            ? (int) $up->first()->dst_definition_id
            : (int) (($down->isNotEmpty() ? $rules[$down->first()->rule_id] ?? null : null)->source_definition_id ?? $failed[0]['definition_id'] ?? 0);
        $anchorAccess = $this->company->effectiveAccess($userId, $systemId, $columnId);
        $seen = $anchorDefinition > 0 && $this->forms->detail($userId, $systemId, $anchorDefinition, $recordId, $anchorAccess) !== null;
        if (! $seen && $approvalInstanceId > 0) {
            // 表单权限看不到，但他是这条记录的审批参与人：实例得真是这个栏目、这条记录的，不能拿别的实例号来套
            $via = $this->workflow->participantRecord($userId, $systemId, $approvalInstanceId);
            $seen = $via !== null && $via['column_id'] === $columnId && $via['record_id'] === $recordId;
        }
        if (! $seen) {
            return $empty;
        }

        $hidden = 0;
        $accesses = [];
        $names = [];
        $present = function (DgLink $link, string $direction) use ($userId, $rules, &$hidden, &$accesses, &$names): ?array {
            $rule = $rules[$link->rule_id] ?? null;
            [$sys, $col, $rec, $def] = $direction === 'down'
                ? [(int) $link->dst_system_id, (int) $link->dst_column_id, (string) $link->dst_record_id, (int) $link->dst_definition_id]
                : [(int) $link->src_system_id, (int) $link->src_column_id, (string) $link->src_record_id, (int) ($rule->source_definition_id ?? 0)];
            /** @var FormAccess $access */
            $access = $accesses["$sys:$col"] ??= $this->company->effectiveAccess($userId, $sys, $col);
            $detail = $def > 0 ? $this->forms->detail($userId, $sys, $def, $rec, $access) : null;
            // 能看这个栏目的全部数据却取不到：那就是删了，照实说；否则分不清是删了还是没权限，只计数
            $seesAll = $access->canRead && $access->createdByUserIds === null;
            if ($detail === null && ! $seesAll) {
                $hidden++;

                return null;
            }
            $names[$sys] ??= $this->company->visibleColumns($userId, $sys);

            return [
                'link_id' => (int) $link->id,
                'direction' => $direction,
                'system_id' => $sys,
                'column_id' => $col,
                'column_name' => $names[$sys][$col]['name'] ?? '',
                'definition_id' => $def,
                'record_id' => $rec,
                'title' => $detail === null ? '' : $this->title($userId, $sys, $def, $detail),
                'deleted' => $detail === null,
                'record_status' => $detail === null ? '' : (string) ($detail['status'] ?? ''),
                'rule_name' => (string) ($rule->name ?? ''),
                'row_no' => $link->src_row_no,
                // 并单出来的关系：几条来源记录合成了一张；来源在那张单据里的那一行还跟不跟（被人删了就不跟了）
                'merged' => $link->group_key !== null,
                'row_gone' => $link->row_state === DgLink::ROW_GONE,
                'status' => (string) $link->status,
                'created_at' => $link->created_at?->format('Y-m-d H:i:s'),
            ];
        };

        $collect = static function (Collection $links, string $direction) use ($present): array {
            $out = [];
            foreach ($links as $link) {
                $row = $present($link, $direction);
                if ($row !== null) {
                    $out[] = $row;
                }
            }

            return $out;
        };

        return ['up' => $collect($up, 'up'), 'down' => $collect($down, 'down'), 'hidden' => $hidden,
            'failed' => array_map(static fn (array $f): array => array_diff_key($f, ['definition_id' => 0]), $failed)];
    }

    /**
     * 这张单触发的规则里，最近一次没成、还没处理的，一条规则一项。重试成功了、后来手工生成了、规则删了的不算。
     *
     * @param  Collection<int, DgLink>  $down  这张单已经生成出来的关系
     * @return list<array{rule_id: int, trigger_id: int, rule_name: string, message: string, definition_id: int}>
     */
    private function failed(int $systemId, int $columnId, string $recordId, Collection $down): array
    {
        $last = DgTrigger::query()->where('source_record_id', $recordId)->where('source_system_id', $systemId)->where('source_column_id', $columnId)
            ->orderByDesc('id')->limit(100)->get(['id', 'rule_id', 'status', 'stage'])->unique('rule_id')->where('status', DgTrigger::STATUS_FAILED);
        $rules = $last->isEmpty() ? collect() : DgRule::query()->whereIn('id', $last->pluck('rule_id')->all())->get()->keyBy('id');
        $out = [];
        foreach ($last as $trigger) {
            $rule = $rules[$trigger->rule_id] ?? null;
            $notice = $trigger->stage === DgTrigger::STAGE_NOTIFY || ($rule !== null && ! RuleConfig::generates($rule->config));
            if ($rule === null || (! $notice && $rule->split_mode === DgRule::SPLIT_RECORD
                && $down->contains(static fn (DgLink $l): bool => (int) $l->rule_id === (int) $rule->id && $l->status === DgLink::STATUS_ACTIVE))) {
                continue;
            }
            $out[] = ['rule_id' => (int) $rule->id, 'trigger_id' => (int) $trigger->id, 'rule_name' => (string) $rule->name,
                'message' => $notice ? '通知没有发出去，已通知管理员' : '没有生成，已通知管理员', 'definition_id' => (int) $rule->source_definition_id];
        }

        return $out;
    }

    /**
     * 给人认的一句话：有流水号用流水号，没有就用第一个有内容的单行文本。
     *
     * @param  array<string, mixed>  $detail
     */
    private function title(int $userId, int $systemId, int $definitionId, array $detail): string
    {
        $schema = $this->forms->fieldSchema($userId, $systemId, $definitionId);
        $values = is_array($detail['root_values'] ?? null) ? $detail['root_values'] : [];

        return $schema === null ? '' : (new FieldCatalog($schema))->recordTitle($values);
    }
}
