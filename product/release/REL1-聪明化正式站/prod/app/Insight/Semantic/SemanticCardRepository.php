<?php

namespace App\Insight\Semantic;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Models\AiFormSemantic;
use App\Models\AiGenBlueprint;
use App\Models\AiGenImportRun;
use App\Models\AiGenSession;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 语义卡的读写。
 *
 * 两条生成路径：
 *  1. syncFromSession —— 发布 / 同步成功后，从蓝图 forms[key].fieldSchema + 最近一次成功导入的 id_map 生成。
 *     这是主路径：蓝图里字段有 __targetFormKey、栏目有 description，信息最全。
 *  2. refreshFromDesigner —— 用户在设计器里改了表单（AI 托管模式下不会，但手工系统会），
 *     从 forms-service 的 designer/definitions 拉最新 schema 重建；sourceColumnId 反查关系目标。
 *
 * 模型补充（purpose / synonyms）是叠在 card 上的，重建时 SemanticEnricher 负责保留。
 */
class SemanticCardRepository
{
    private const TIMEOUT = 15;

    public function __construct(
        private readonly SemanticCardBuilder $builder,
    ) {}

    /**
     * 一个系统当前可用的语义卡（含 stale 的，stale 只是提醒要刷新，不是不能用）。
     *
     * @return Collection<int, AiFormSemantic>
     */
    public function forSystem(int $companyId, int $systemAppId): Collection
    {
        return AiFormSemantic::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->orderBy('id')
            ->get();
    }

    public function findByKey(int $companyId, int $systemAppId, string $formKey): ?AiFormSemantic
    {
        $query = AiFormSemantic::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId);

        if (str_starts_with($formKey, 'col_') && ctype_digit(substr($formKey, 4))) {
            return (clone $query)->where('column_id', (int) substr($formKey, 4))->first()
                ?? $query->where('column_key', $formKey)->first();
        }

        return $query->where('column_key', $formKey)->first();
    }

    /**
     * 从一个已发布的 AI 会话生成 / 更新该系统全部表单的语义卡。
     *
     * @return array{created: int, updated: int, unchanged: int, skipped: int}
     */
    public function syncFromSession(AiGenSession $session): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'skipped' => 0];

        $systemAppId = (int) $session->target_system_app_id;
        $blueprintId = (int) $session->published_blueprint_id;

        if ($systemAppId <= 0 || $blueprintId <= 0) {
            return $stats;
        }

        $row = AiGenBlueprint::query()->find($blueprintId);
        if ($row === null || ! is_array($row->blueprint_json)) {
            return $stats;
        }

        $blueprint = new Blueprint($row->blueprint_json);
        $idMap = $this->latestIdMap($session);
        $columnIds = is_array($idMap['columns'] ?? null) ? $idMap['columns'] : [];
        $definitionIds = is_array($idMap['definitions'] ?? null) ? $idMap['definitions'] : [];

        // sourceColumnId → formKey，供 select_data 反查（蓝图里一般还留着 __targetFormKey，这是兜底）
        $keyByColumnId = [];
        foreach ($columnIds as $key => $id) {
            $keyByColumnId[(string) $id] = (string) $key;
        }

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $columnId = (int) ($columnIds[$key] ?? 0);

            if ($key === '' || $columnId <= 0) {
                $stats['skipped']++;

                continue;
            }

            $fieldSchema = $blueprint->fields($key);
            if ($fieldSchema === []) {
                $stats['skipped']++;

                continue;
            }

            $card = $this->builder->build($column, $fieldSchema, $keyByColumnId);
            $result = $this->upsert(
                companyId: (int) $session->company_id,
                systemAppId: $systemAppId,
                columnId: $columnId,
                definitionId: (int) ($definitionIds[$key] ?? 0) ?: null,
                columnKey: $key,
                card: $card,
                fingerprint: SemanticCardBuilder::fingerprint($fieldSchema),
                source: 'generated',
            );
            $stats[$result]++;
        }

        return $stats;
    }

    /**
     * 从 forms-service 最新的设计器定义重建一张卡。
     *
     * 找不到定义（表单被删）→ 标 stale 并返回 null；拉取失败抛 RuntimeException。
     */
    public function refreshFromDesigner(int $companyId, int $systemAppId, int $columnId, ?string $columnKey = null, ?string $name = null): ?AiFormSemantic
    {
        $existing = AiFormSemantic::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->first();

        // forms-service 修复后不再接受缺身份头的请求（审计 Z-044）：带上当前请求的操作人；
        // 命令行里没有操作人（ai:insight-semantics），只带企业和服务间口令
        $headers = ['X-Company-Id' => (string) $companyId, 'X-System-Id' => (string) $systemAppId] + \App\Support\ServiceAuth::token();
        $actor = \App\Billing\UsageContext::current();
        if ($actor->companyId() === $companyId && ($actor->userId() ?? 0) > 0) {
            $headers['X-User-Id'] = (string) $actor->userId();
        }

        try {
            $response = Http::timeout(self::TIMEOUT)
                ->acceptJson()
                ->withHeaders($headers)
                ->get(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/designer/definitions', [
                    'system_id' => $systemAppId,
                    'column_id' => $columnId,
                ]);
        } catch (ConnectionException $e) {
            throw new \RuntimeException('forms-service 不可达：'.$e->getMessage(), 0, $e);
        }

        if ($response->status() === 404) {
            $existing?->update(['stale' => true]);

            return null;
        }

        if ($response->failed()) {
            throw new \RuntimeException('拉取表单定义失败：HTTP '.$response->status().' '.mb_substr((string) $response->body(), 0, 200));
        }

        $schema = $response->json('schema');
        $fieldSchema = is_array($schema['fieldSchema'] ?? null) ? array_values($schema['fieldSchema']) : [];
        $title = (string) ($response->json('title') ?? ($schema['formSchema']['title'] ?? ''));

        // 同系统里其它卡的 column_id → key，用来把 sourceColumnId 翻回表单 key
        $keyByColumnId = [];
        foreach ($this->forSystem($companyId, $systemAppId) as $card) {
            $keyByColumnId[(string) $card->column_id] = $card->formKey();
        }

        $key = $columnKey ?: ($existing?->column_key ?: 'col_'.$columnId);
        $column = [
            'key' => $key,
            'name' => $name ?: ($title !== '' ? $title : ($existing?->name ?: '未命名表单')),
            'node_type' => $existing?->node_type ?: 'form',
            'description' => (string) ($existing?->card['purpose'] ?? ''),
        ];

        $card = $this->builder->build($column, $fieldSchema, $keyByColumnId);
        if ($existing !== null) {
            $card = SemanticEnricher::carryOver($existing->card ?? [], $card);
        }

        $this->upsert(
            companyId: $companyId,
            systemAppId: $systemAppId,
            columnId: $columnId,
            definitionId: (int) ($response->json('id') ?? 0) ?: $existing?->definition_id,
            columnKey: $key,
            card: $card,
            fingerprint: SemanticCardBuilder::fingerprint($fieldSchema),
            source: 'refreshed',
        );

        return AiFormSemantic::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->first();
    }

    /** 刷新一个系统下所有已有的卡。返回 {refreshed, removed, failed} */
    public function refreshSystem(int $companyId, int $systemAppId): array
    {
        $stats = ['refreshed' => 0, 'removed' => 0, 'failed' => 0];

        foreach ($this->forSystem($companyId, $systemAppId) as $card) {
            try {
                $result = $this->refreshFromDesigner($companyId, $systemAppId, (int) $card->column_id, $card->column_key, $card->name);
                $stats[$result === null ? 'removed' : 'refreshed']++;
            } catch (\Throwable $e) {
                $stats['failed']++;
                Log::warning('ai-insight: 语义卡刷新失败', [
                    'company_id' => $companyId,
                    'system_app_id' => $systemAppId,
                    'column_id' => $card->column_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $stats;
    }

    public function markStale(int $companyId, int $systemAppId, ?int $columnId = null): int
    {
        $query = AiFormSemantic::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId);

        if ($columnId !== null) {
            $query->where('column_id', $columnId);
        }

        return $query->update(['stale' => true]);
    }

    /** 把模型补充写回卡片（purpose / synonyms / caveats 追加） */
    public function saveEnrichment(AiFormSemantic $card, array $enrichment): AiFormSemantic
    {
        $card->update([
            'card' => SemanticEnricher::apply($card->card ?? [], $enrichment),
            'source' => 'enriched',
        ]);

        return $card->refresh();
    }

    /** @return 'created'|'updated'|'unchanged' */
    private function upsert(
        int $companyId,
        int $systemAppId,
        int $columnId,
        ?int $definitionId,
        string $columnKey,
        array $card,
        string $fingerprint,
        string $source,
    ): string {
        $existing = AiFormSemantic::query()
            ->where('company_id', $companyId)
            ->where('system_app_id', $systemAppId)
            ->where('column_id', $columnId)
            ->first();

        if ($existing === null) {
            AiFormSemantic::query()->create([
                'company_id' => $companyId,
                'system_app_id' => $systemAppId,
                'column_id' => $columnId,
                'definition_id' => $definitionId,
                'column_key' => $columnKey,
                'name' => $card['name'],
                'node_type' => $card['node_type'],
                'card' => $card,
                'source' => $source,
                'fingerprint' => $fingerprint,
                'stale' => false,
            ]);

            return 'created';
        }

        if ($existing->fingerprint === $fingerprint && ! $existing->stale && $existing->source !== 'generated') {
            // 结构没变且已经有模型补充：只更新 definition_id，别把补充冲掉
            $existing->update(['definition_id' => $definitionId ?? $existing->definition_id]);

            return 'unchanged';
        }

        $merged = $existing->source === 'enriched'
            ? SemanticEnricher::carryOver($existing->card ?? [], $card)
            : $card;

        $existing->update([
            'definition_id' => $definitionId ?? $existing->definition_id,
            'column_key' => $columnKey,
            'name' => $merged['name'],
            'node_type' => $merged['node_type'],
            'card' => $merged,
            'source' => $existing->source === 'enriched' && $existing->fingerprint === $fingerprint ? 'enriched' : $source,
            'fingerprint' => $fingerprint,
            'stale' => false,
        ]);

        return $existing->fingerprint === $fingerprint ? 'unchanged' : 'updated';
    }

    /** @return array<string, mixed> 最近一次成功的结构性导入（import / sync）的 id_map */
    private function latestIdMap(AiGenSession $session): array
    {
        $run = AiGenImportRun::query()
            ->where('session_id', $session->id)
            ->whereIn('kind', AiGenImportRun::STRUCTURAL_KINDS)
            ->whereNotNull('id_map_json')
            ->orderByDesc('id')
            ->first();

        return is_array($run?->id_map_json) ? $run->id_map_json : [];
    }
}
