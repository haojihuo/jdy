<?php

namespace App\Docgen\Links;

use App\Docgen\Platform\CompanyClient;
use App\Docgen\Platform\FormAccess;
use App\Docgen\Platform\FormsClient;
use App\Docgen\Platform\WorkflowClient;
use App\Docgen\Rules\FieldCatalog;
use App\Models\DgLink;
use App\Models\DgRule;
use Illuminate\Support\Collection;

/**
 * 上查下查：一条记录是从哪几张单据生成来的（上游）、又生成了哪几张（下游）。一次只查一层。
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
     * @return array{up: list<array<string, mixed>>, down: list<array<string, mixed>>, hidden: int}
     */
    public function trace(int $userId, int $systemId, int $columnId, string $recordId, int $approvalInstanceId = 0): array
    {
        $empty = ['up' => [], 'down' => [], 'hidden' => 0];
        if ($systemId <= 0 || $columnId <= 0 || ! $this->forms->isRecordId($recordId)) {
            return $empty;
        }
        $limit = (int) config('docgen.links_per_level');
        // 并单的占位（目标单据还没建出来，dst_record_id 是空的）不算关系
        $down = DgLink::query()->where('src_system_id', $systemId)->where('src_column_id', $columnId)
            ->where('src_record_id', $recordId)->where('status', '!=', DgLink::STATUS_PENDING)->orderBy('id')->limit($limit)->get();
        $up = DgLink::query()->where('dst_system_id', $systemId)->where('dst_column_id', $columnId)
            ->where('dst_record_id', $recordId)->where('status', '!=', DgLink::STATUS_PENDING)->orderBy('id')->limit($limit)->get();
        if ($down->isEmpty() && $up->isEmpty()) {
            return $empty;
        }

        $rules = DgRule::withTrashed()->whereIn('id', $down->pluck('rule_id')->merge($up->pluck('rule_id'))->unique()->all())
            ->get()->keyBy('id');

        // 先确认他看得到这条记录本身
        $anchorDefinition = $up->isNotEmpty()
            ? (int) $up->first()->dst_definition_id
            : (int) ($rules[$down->first()->rule_id]->source_definition_id ?? 0);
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

        return ['up' => $collect($up, 'up'), 'down' => $collect($down, 'down'), 'hidden' => $hidden];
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
