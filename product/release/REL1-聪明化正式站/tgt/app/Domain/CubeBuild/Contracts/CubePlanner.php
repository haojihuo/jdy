<?php

namespace App\Domain\CubeBuild\Contracts;

use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Models\AiGenSession;

/**
 * 把蓝图变成一批批步骤（D2 实现，在服务容器里绑定）。契约 37 · 6.11。
 *
 * 三个方法都在请求里同步调用，nextBatches / replan 还在数据库事务里：**不许调模型、不许发网络请求**。
 *
 * $snapshot = 系统现状（SystemReader::catalog）：{system, groups[], forms[{column_id,name,node_type,parent_id,definition_id?}]}。
 *
 * 一批的写法（和 sample-run.json 一样，但不写 id / seq / status / writes）：
 *   ref        本次搭建里唯一，例如 "form:repair"；不写就用 "{kind}:{target.key}"
 *   kind       structure | form | approval
 *   title, pace (slow|normal|fast), depends_on (别的批的 ref)
 *   target     {kind: group|form|flow, key, name, node_type?, column_id?（改已有表单时给）, form?（审批流：所属表单的代号）}
 *   fields     代号 → {label, type, parent}；改已有表单时，原有字段带上 id
 *   steps      [{action, params, say, why?, risk?, rule?}]
 */
interface CubePlanner
{
    /**
     * 开始前给人看的清单：groups、forms、flows、points{min,max,balance,enough}、seconds、notes。
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function preview(AiGenSession $session, array $snapshot): array;

    /**
     * 还没排进去的新批。已有的批在 $existing 里（按 seq），别重复给。
     *
     * @param  array<string, mixed>  $snapshot
     * @param  list<CubeBatch>  $existing
     */
    public function nextBatches(CubeRun $run, array $snapshot, array $existing): PlanChunk;

    /**
     * @param  string  $reason  takeover | conflict | failed
     * @param  array<string, mixed>|null  $current  画布现在的样子（前端报的）
     * @param  array<string, mixed>  $snapshot
     */
    public function replan(CubeRun $run, CubeBatch $batch, string $reason, ?array $current, array $snapshot): ReplanResult;
}
