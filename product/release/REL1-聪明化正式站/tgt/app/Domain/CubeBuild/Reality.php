<?php

namespace App\Domain\CubeBuild;

use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeStep;
use App\Domain\CubeBuild\Models\CubeTicket;

/**
 * 对照真实系统判断「这一步到底做成没有」（契约 37 · 6.6）。保存超时后先查再定，不盲目重试。
 * 只读不写；要发网络请求，所以在事务外面调。
 */
class Reality
{
    public function __construct(private readonly SystemReader $reader, private readonly BatchStore $store) {}

    /** @return array{state: 'done'|'not_done'|'conflict'|'unknown', ids: array<string, mixed>, retry_ms?: int} */
    public function inspect(CubeRun $run, CubeBatch $batch, CubeStep $step, int $userId): array
    {
        if (! $step->writes) {
            return ['state' => $step->settled() ? 'done' : 'not_done', 'ids' => []];
        }
        $ev = $step->evidence_json ?? [];
        try {
            $result = match ($step->action) {
                'tree.addGroup', 'tree.newForm', 'form.rename' => $this->column($run, $batch, $step, $userId, $ev),
                'form.save' => $this->form($run, $batch, $step, $userId, $ev),
                default => $this->flow($run, $batch, $step, $userId, $ev),
            };
        } catch (CubeError) {
            return ['state' => 'unknown', 'ids' => [], 'retry_ms' => 3000];
        }
        // 请求可能还在路上：刚放行不久又没有结果（或网关等超时了，后面的服务可能还在存），先等等再查，别急着说没成
        if ($result['state'] === 'not_done' && (int) ($ev['status'] ?? 500) >= 500 && $this->inFlight($step)) {
            return ['state' => 'unknown', 'ids' => [], 'retry_ms' => 3000];
        }

        return $result;
    }

    private function inFlight(CubeStep $step): bool
    {
        return CubeTicket::query()->where('step_id', $step->id)->whereNotNull('used_json')->where('updated_at', '>', now()->subSeconds(15))->exists();
    }

    /** 建栏目用的防重复编号：同一个东西同一代永远是同一个 */
    public function clientNodeId(CubeRun $run, CubeBatch $batch): string
    {
        $o = $this->store->target($run, $batch);

        return 'cube-'.$o?->id.'-g'.($o?->generation ?? 1);
    }

    private function column(CubeRun $run, CubeBatch $batch, CubeStep $step, int $userId, array $ev): array
    {
        $node = $this->clientNodeId($run, $batch);
        $real = $this->store->columnId($run, $batch);
        foreach ($this->reader->columns($run->company_id, $userId, $run->system_app_id) as $c) {
            $mine = (string) ($c['client_node_id'] ?? '') === $node || ($real !== null && (int) $c['id'] === $real) || ((int) $c['id'] === (int) ($ev['column_id'] ?? 0) && ($ev['landed'] ?? false));
            if ($mine) {
                $ok = $step->action !== 'form.rename' || (string) ($c['name'] ?? '') === (string) $step->params_json['name'];

                return ['state' => $ok ? 'done' : 'not_done', 'ids' => ['column_id' => (int) $c['id'], 'name' => (string) ($c['name'] ?? '')]];
            }
        }

        // 动手前人刚好自己建了同名分组：引擎看到就没再建，用他那个（登记成人建的）
        if ($step->action === 'tree.addGroup' && $real === null && ($step->receipt_json['status'] ?? '') === 'skipped') {
            foreach ($this->reader->columns($run->company_id, $userId, $run->system_app_id) as $c) {
                if (($c['node_type'] ?? '') === 'group' && ($c['parent_id'] ?? null) === null && (string) ($c['name'] ?? '') === (string) $step->params_json['name']) {
                    return ['state' => 'done', 'ids' => ['column_id' => (int) $c['id'], 'name' => (string) $c['name'], 'adopted' => true]];
                }
            }
        }

        // 记得建过、现在却没有了 = 被人删了
        return ['state' => ($real !== null || ($ev['landed'] ?? false)) ? 'conflict' : 'not_done', 'ids' => []];
    }

    private function form(CubeRun $run, CubeBatch $batch, CubeStep $step, int $userId, array $ev): array
    {
        $column = $this->store->columnId($run, $batch);
        if ($column === null) {
            return ['state' => 'not_done', 'ids' => []];
        }
        $def = $this->reader->definition($run->company_id, $userId, $run->system_app_id, $column);
        $ids = ['column_id' => $column, 'definition_id' => $def['id']];
        if (($ev['landed'] ?? false) && $def['id'] !== null && $def['id'] === (int) ($ev['definition_id'] ?? 0)) {
            return ['state' => 'done', 'ids' => $ids];
        }
        if ($def['id'] === ($batch->base_json['definition_id'] ?? null)) {
            return ['state' => 'not_done', 'ids' => $ids];
        }
        // 有新版本但没收到回报：这次放行过、而且 AI 加的字段全在里面，才认作是自己存的那次
        $have = array_column($def['fields'], 'id');
        $mine = array_values(array_filter(array_map(static fn ($f) => ($f['mine'] ?? false) ? ($f['id'] ?? null) : null, $batch->fields_json ?? [])));
        $passed = CubeTicket::query()->where('step_id', $step->id)->whereNotNull('used_json')->exists();

        return ['state' => $passed && $mine !== [] && array_diff($mine, $have) === [] ? 'done' : 'conflict', 'ids' => $ids];
    }

    private function flow(CubeRun $run, CubeBatch $batch, CubeStep $step, int $userId, array $ev): array
    {
        $column = $this->store->columnId($run, $batch);
        if ($column === null) {
            return ['state' => 'not_done', 'ids' => []];
        }
        $flow = $this->reader->flow($run->company_id, $userId, $run->system_app_id, $column);
        $ids = ['column_id' => $column, 'flow_id' => $flow['id'], 'flow_updated_at' => $flow['mark']];
        if (($ev['landed'] ?? false) && $flow['id'] !== null && $flow['id'] === (int) ($ev['flow_id'] ?? 0)) {
            return ['state' => 'done', 'ids' => $ids];
        }
        if ($flow['id'] === ($batch->base_json['flow_id'] ?? null) && $flow['mark'] === ($batch->base_json['flow_updated_at'] ?? null)) {
            return ['state' => 'not_done', 'ids' => $ids];
        }
        $json = json_encode($flow['nodes']);
        $refs = array_filter($batch->refs_json ?? [], 'is_string');
        $all = $refs !== [] && array_filter($refs, static fn ($id) => ! str_contains((string) $json, '"'.$id.'"')) === [];
        $passed = CubeTicket::query()->where('step_id', $step->id)->whereNotNull('used_json')->exists();

        return ['state' => $passed && $all ? 'done' : 'conflict', 'ids' => $ids];
    }
}
