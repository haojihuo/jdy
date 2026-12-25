<?php

namespace App\Domain\Generation\Blueprint;

use App\Domain\Generation\Import\ImportRunService;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Publish\Sync\SyncIncompleteException;
use App\Models\AiGenSession;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * 蓝图版本仓库。每次模型产出与每次人工编辑都存一版，永不原地覆盖 ——
 * 这样任意阶段都能回退重跑，也能在导入出问题时精确复现当时的输入。
 */
class BlueprintRepository
{
    /**
     * 写入新版本。version 在事务内取 max+1，避免并发下重复。
     *
     * 这是所有蓝图写入（对话改、设计器手改、撤回、方案执行）的唯一出口，所以「同步没完成」的锁放在这里
     * （契约 43 · 7.5）：在用系统停在半路时再改蓝图，重试同步就对不上了，一处拦住全拦住。
     *
     * @throws SyncIncompleteException
     */
    public function save(
        AiGenSession $session,
        Stage $stage,
        Blueprint $blueprint,
        string $source = 'ai',
        ?int $createdBy = null,
    ): AiGenBlueprint {
        if ($session->id !== null && ImportRunService::syncIncomplete((int) $session->id)) {
            throw new SyncIncompleteException;
        }

        $record = DB::transaction(function () use ($session, $stage, $blueprint, $source, $createdBy): AiGenBlueprint {
            $previous = AiGenBlueprint::query()
                ->where('session_id', $session->id)
                ->lockForUpdate()
                ->orderByDesc('version')
                ->first();

            return AiGenBlueprint::query()->create([
                'session_id' => $session->id,
                'stage' => $stage->value,
                'version' => ($previous?->version ?? 0) + 1,
                'source' => $source,
                'blueprint_json' => $blueprint->toArray(),
                'diff_json' => $this->summarizeDiff(
                    Blueprint::fromArray($previous?->blueprint_json),
                    $blueprint,
                ),
                'confirmed' => false,
                'created_by' => $createdBy,
            ]);
        });

        // 正式版本一落库，半成品就没有存在的理由了
        $this->clearWorking($session);

        return $record;
    }

    /** 「平台真实样子」快照占用的版本号：每个会话最多一份，不进版本历史，永远不会被当成最新一版 */
    public const SNAPSHOT_VERSION = 0;

    /**
     * 存「平台真实样子」的快照（见 Import\AsBuilt）。
     *
     * 它不是客户改出来的一版，所以不走 save()：不占版本号、不清工作蓝图、撤回也碰不到它。
     *
     * @param  array<string, mixed>  $blueprint
     */
    public function saveSnapshot(AiGenSession $session, array $blueprint, ?int $createdBy = null): AiGenBlueprint
    {
        $record = AiGenBlueprint::query()->updateOrCreate(
            ['session_id' => $session->id, 'version' => self::SNAPSHOT_VERSION],
            [
                'stage' => Stage::Import->value,
                'source' => 'system',
                'blueprint_json' => $blueprint,
                'diff_json' => null,
                'confirmed' => false,
                'created_by' => $createdBy,
            ],
        );
        // 系统卡片的摘要按蓝图编号缓存，这一份会原地更新
        Cache::forget('ai:system-card:'.$record->id);

        return $record;
    }

    /**
     * 当前最新蓝图；没有任何版本时返回空蓝图。
     *
     * 流水线进行中有工作蓝图（已经生成好的那几张表单）就优先用它：此刻它比最近一个
     * 正式版本更接近真相，用户看到的也该是「表单一张张长出来」而不是整批跑完才一起出现。
     */
    public function latest(AiGenSession $session): Blueprint
    {
        $working = $session->working_json;

        if (is_array($working) && $working !== []) {
            return Blueprint::fromArray($working);
        }

        return Blueprint::fromArray($session->latestBlueprint()?->blueprint_json);
    }

    /**
     * 写工作蓝图：流水线每做完一项就把整份快照存一遍。
     *
     * 不开版本：几十张表单就几十个版本，版本历史会被淹掉；而且半成品不该成为
     * 可回退的目标。只记在会话上，正式版本一落库就清。
     */
    public function saveWorking(AiGenSession $session, Blueprint $blueprint): void
    {
        $payload = $blueprint->toArray();

        AiGenSession::query()->whereKey($session->id)->update([
            'working_json' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
        ]);

        // 内存里的模型跟上，但不标脏：之后别的 update() 不该把这几百 KB 再写一遍
        $session->working_json = $payload;
        $session->syncOriginalAttribute('working_json');
    }

    public function clearWorking(AiGenSession $session): void
    {
        AiGenSession::query()
            ->whereKey($session->id)
            ->whereNotNull('working_json')
            ->update(['working_json' => null]);

        $session->working_json = null;
        $session->syncOriginalAttribute('working_json');
    }

    public function latestRecord(AiGenSession $session, ?Stage $stage = null): ?AiGenBlueprint
    {
        return $session->latestBlueprint($stage);
    }

    /** 某阶段最近一次已确认的蓝图，用于判断上游是否就绪 */
    public function latestConfirmed(AiGenSession $session, Stage $stage): ?AiGenBlueprint
    {
        return AiGenBlueprint::query()
            ->where('session_id', $session->id)
            ->where('stage', $stage->value)
            ->where('confirmed', true)
            ->orderByDesc('version')
            ->first();
    }

    public function confirm(AiGenBlueprint $blueprint): AiGenBlueprint
    {
        $blueprint->update(['confirmed' => true]);

        return $blueprint->refresh();
    }

    /**
     * 回退：把历史版本内容复制成一个新版本，而不是删掉后面的版本，
     * 保留完整审计轨迹。
     */
    public function revertTo(AiGenSession $session, AiGenBlueprint $target, ?int $createdBy = null): AiGenBlueprint
    {
        return $this->save(
            $session,
            $target->stage,
            Blueprint::fromArray($target->blueprint_json),
            'human',
            $createdBy,
        );
    }

    /** @return Collection<int, AiGenBlueprint> */
    public function versions(AiGenSession $session)
    {
        return AiGenBlueprint::query()
            ->where('session_id', $session->id)
            ->where('version', '>', self::SNAPSHOT_VERSION)
            ->orderByDesc('version')
            ->get(['id', 'stage', 'version', 'source', 'confirmed', 'diff_json', 'created_by', 'created_at']);
    }

    /**
     * 差异摘要，只统计前端需要高亮的几个维度，不做逐字段 diff ——
     * 蓝图动辄上千行，全量 diff 存起来不划算。
     */
    private function summarizeDiff(Blueprint $before, Blueprint $after): array
    {
        $formFieldCounts = static function (Blueprint $bp): array {
            $counts = [];

            foreach ($bp->forms() as $key => $form) {
                $counts[$key] = is_array($form['fields'] ?? null) ? count($form['fields']) : 0;
            }

            return $counts;
        };

        $beforeCounts = $formFieldCounts($before);
        $afterCounts = $formFieldCounts($after);

        return [
            'columns' => [
                'before' => count($before->columns()),
                'after' => count($after->columns()),
            ],
            'forms' => [
                'before' => count($beforeCounts),
                'after' => count($afterCounts),
                'added' => array_values(array_diff(array_keys($afterCounts), array_keys($beforeCounts))),
                'removed' => array_values(array_diff(array_keys($beforeCounts), array_keys($afterCounts))),
            ],
            'fields_total' => [
                'before' => array_sum($beforeCounts),
                'after' => array_sum($afterCounts),
            ],
            'print_templates' => [
                'before' => count($before->printTemplates()),
                'after' => count($after->printTemplates()),
            ],
            'approval_flows' => [
                'before' => count($before->approvalFlows()),
                'after' => count($after->approvalFlows()),
            ],
        ];
    }
}
