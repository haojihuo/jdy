<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Actions\Data\FormsClient;
use App\Insight\Access\ScopeResolver;
use App\Models\AiGenImportRun;
use App\Models\AiGenPlan;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 平台上手工配的、蓝图里没有的关联（契约 43 · 3.4）：第一期只读已发布单据在平台上的当前表单定义，
 * 找出客户在设计器里手工加的「选择数据 / 带入 / 显示」。读得到就读，读不到就明说（unavailable），绝不当作没有。
 *
 * 只读 id_map 里属于本会话蓝图的单据；用请求人本人的权限读，读不了的算 unavailable。结果 60 秒缓存在 platform_refs_json。
 */
class PlatformRefs
{
    public const TTL_SECONDS = 60;

    public function __construct(private readonly ScopeResolver $scopes, private readonly DataImpact $impact) {}

    /** @return array{coverage: string, edges: list<array>, fresh: bool} */
    public function fetch(AiGenSession $session, AiGenPlan $plan, int $userId): array
    {
        if (! EditMode::published($session)) {
            return ['coverage' => 'not_applicable', 'edges' => [], 'fresh' => false];
        }
        $cached = is_array($plan->platform_refs_json) ? $plan->platform_refs_json : null;
        if ($cached !== null && strtotime((string) ($cached['fetched_at'] ?? '')) >= time() - self::TTL_SECONDS) {
            return ['coverage' => (string) ($cached['coverage']['platform_forms'] ?? 'unavailable'), 'edges' => $cached['edges'] ?? [], 'fresh' => false];
        }

        $before = is_array($plan->refs_before_json) ? $plan->refs_before_json : ['edges' => [], 'forms' => []];
        $known = array_flip(array_column($before['edges'] ?? [], 'id'));
        $formKeys = array_values(array_filter(array_keys($before['forms'] ?? []), static fn (string $k): bool => ! str_starts_with($k, ReferenceIndex::DF_PREFIX)));
        $columns = $this->impact->columns($session, $formKeys);
        $byColumn = array_flip($columns);
        $definitions = $this->definitionKeys($session, $formKeys);

        $edges = [];
        $ok = true;
        $started = microtime(true);
        foreach ($columns as $form => $columnId) {
            if (microtime(true) - $started > DataImpact::BUDGET_SECONDS) {
                $ok = false;
                break;
            }
            try {
                $access = $this->scopes->resolve((int) $session->company_id, $userId, (int) $session->target_system_app_id, $columnId);
                if (! $access->canRead) {
                    $ok = false;

                    continue;
                }
                $client = new FormsClient((int) $session->company_id, $userId, (int) $session->target_system_app_id, $columnId, $access);
                $fields = $client->definition()['schema']->fields();
            } catch (Throwable) {
                $ok = false;

                continue;
            }
            foreach ($fields as $f) {
                if (! is_array($f) || ($f['type'] ?? '') !== 'select_data') {
                    continue;
                }
                $s = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
                $target = (string) ($s['__targetFormKey'] ?? '');
                // 发布时 __ 开头的中间键被剥掉，平台上存的是 sourceColumnId / sourceDefinitionId（BlueprintSyncer::resolveReferences）
                if ($target === '' && isset($s['sourceColumnId'])) {
                    $target = (string) ($byColumn[(int) $s['sourceColumnId']] ?? '');
                }
                if ($target === '' && isset($s['sourceDefinitionId'])) {
                    $target = (string) ($definitions[(int) $s['sourceDefinitionId']] ?? '');
                }
                if ($target === '' || ! in_array($target, $formKeys, true)) {
                    continue;
                }
                $fid = (string) ($f['id'] ?? '');
                $candidates = [[
                    'kind' => 'select_data', 'cross_form' => $target !== $form,
                    'user' => ['form' => $form, 'field' => $fid, 'node' => null, 'data_flow' => null, 'print' => null],
                    'target' => ['form' => $target, 'field' => null], 'via' => null,
                    'label' => '（平台里手工设置的）「'.(string) ($f['label'] ?? '').'」从另一张单里选',
                ]];
                foreach (is_array($s['mappingRules'] ?? null) ? $s['mappingRules'] : [] as $r) {
                    if (! is_array($r) || ($r['sourceFieldId'] ?? '') === '' || ($r['targetFieldId'] ?? '') === '') {
                        continue;
                    }
                    $candidates[] = [
                        'kind' => 'carry', 'cross_form' => $target !== $form,
                        'user' => ['form' => $form, 'field' => (string) $r['targetFieldId'], 'node' => null, 'data_flow' => null, 'print' => null],
                        'target' => ['form' => $target, 'field' => (string) $r['sourceFieldId']], 'via' => ['form' => $form, 'field' => $fid],
                        'label' => '（平台里手工设置的）「'.(string) ($r['targetFieldLabel'] ?? '').'」从另一张单带过来',
                    ];
                }
                foreach ($candidates as $e) {
                    $e['id'] = ReferenceIndex::edgeId($e);
                    $e['source'] = 'platform';
                    if (! isset($known[$e['id']])) {
                        $edges[$e['id']] = $e;
                    }
                }
            }
        }
        $coverage = $ok && $columns !== [] ? 'read' : 'unavailable';
        // R2：平台上手工配的单据生成规则（docgen）。读不到就明说，绝不当作没有
        [$docCoverage, $docEdges] = $this->docRules($session, $byColumn, $userId);
        foreach ($docEdges as $e) {
            if (! isset($known[$e['id']])) {
                $edges[$e['id']] = $e;
            }
        }
        Log::info('ai.plan.platform_refs', ['plan_id' => $plan->id, 'coverage' => $coverage, 'doc_rules' => $docCoverage, 'edges' => count($edges)]);
        $plan->update(['platform_refs_json' => ['fetched_at' => now()->toIso8601String(), 'coverage' => ['platform_forms' => $coverage, 'doc_rules' => $docCoverage], 'edges' => array_values($edges)]]);

        return ['coverage' => $coverage, 'edges' => array_values($edges), 'fresh' => true];
    }

    /**
     * 平台上的单据生成规则里，不是 AI 发布时建的那几条（地址簿 doc_rules 里没有的）→ 边。
     * 来源、目标都要是本会话蓝图里的单据；字段按 id 对（AI 建的表单字段 id 就是蓝图里的 fld_N）。
     *
     * @param  array<int, string>  $byColumn  column_id → 栏目 key
     * @return array{0: string, 1: list<array>}  [coverage: read | unavailable | not_checked, 边]
     */
    private function docRules(AiGenSession $session, array $byColumn, int $userId): array
    {
        if (! \App\Publish\DocgenClient::configured() || $byColumn === []) {
            return ['not_checked', []];
        }
        try {
            $rules = (new \App\Publish\DocgenClient((int) $session->company_id, $userId))->rules((int) $session->target_system_app_id);
        } catch (Throwable) {
            return ['unavailable', []];
        }

        $run = AiGenImportRun::query()
            ->where('session_id', $session->id)
            ->where('company_id', $session->company_id)
            ->whereNotNull('id_map_json')
            ->orderByDesc('id')
            ->first();
        $ours = [];
        foreach (is_array($run?->id_map_json['doc_rules'] ?? null) ? $run->id_map_json['doc_rules'] : [] as $entry) {
            $ours[(int) (is_array($entry) ? ($entry['id'] ?? 0) : $entry)] = true;
        }

        $edges = [];
        foreach ($rules as $rule) {
            if (isset($ours[(int) ($rule['id'] ?? 0)])) {
                continue;
            }
            $source = (string) ($byColumn[(int) ($rule['source_column_id'] ?? 0)] ?? '');
            $target = (string) ($byColumn[(int) ($rule['target_column_id'] ?? 0)] ?? '');
            if ($source === '' || $target === '' || $source === $target) {
                continue;
            }
            $config = is_array($rule['config'] ?? null) ? $rule['config'] : [];
            $shape = [
                'mappings' => is_array($config['mappings'] ?? null) ? $config['mappings'] : [],
                'subforms' => is_array($config['subforms'] ?? null) ? $config['subforms'] : [],
                'conditions' => is_array($config['conditions'] ?? null) ? $config['conditions'] : [],
                'writebacks' => array_values(array_filter(is_array($config['writebacks'] ?? null) ? $config['writebacks'] : [], static fn ($w): bool => is_array($w) && ($w['to']['kind'] ?? 'source') === 'source')),
                'split' => (string) ($rule['split_mode'] ?? 'record'),
                'row_subform' => (string) ($rule['source_subform_id'] ?? ''),
            ];
            $name = (string) ($rule['name'] ?? '');
            foreach (ReferenceIndex::docRuleEdges($source, $target, $shape, (string) ($rule['source_name'] ?? $source), (string) ($rule['target_name'] ?? $target)) as $e) {
                $e['source'] = 'platform';
                $e['label'] = '（平台里手工设置的）生成规则「'.$name.'」'.($e['target']['field'] !== null ? '用到这一项' : '');
                $e['platform_rule_id'] = (int) ($rule['id'] ?? 0);
                $edges[$e['id']] = $e;
            }
        }

        return ['read', array_values($edges)];
    }

    /** 平台表单定义 id → 栏目 key（id_map 的 definitions 段，只认本会话蓝图里的） @return array<int, string> */
    private function definitionKeys(AiGenSession $session, array $keys): array
    {
        $run = AiGenImportRun::query()
            ->where('session_id', $session->id)
            ->where('company_id', $session->company_id)
            ->whereIn('kind', AiGenImportRun::STRUCTURAL_KINDS)
            ->whereNotNull('id_map_json')
            ->orderByDesc('id')
            ->first();
        $map = $run?->id_map_json['definitions'] ?? null;
        $out = [];
        foreach (is_array($map) ? $map : [] as $key => $id) {
            if (in_array((string) $key, $keys, true) && is_numeric($id)) {
                $out[(int) $id] = (string) $key;
            }
        }

        return $out;
    }
}
