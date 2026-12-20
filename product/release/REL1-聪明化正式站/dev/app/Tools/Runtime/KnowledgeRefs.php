<?php

namespace App\Tools\Runtime;

use App\Models\AiExpert;
use App\Models\AiExpertKnowledge;
use App\Tools\Definition\ToolDefinition;

/**
 * 把工具引用的企业专家库（logic.knowledge_refs）换成可以喂给模型的参考资料（第三批）。
 *
 * 权限隔离：只取「平台内置 + 本企业自己」的专家（AiExpert::scopeVisibleTo），别家企业的 id 写进定义也取不到；
 * 来源追溯：每段资料都带 name（专家 · 知识标题）与 source（expert:{id}/knowledge:{id}），运行结果的 sources 原样返回，
 * 模型在 evidence 里引用资料时写的就是这个 name。
 * 预算：所有引用合计不超过 tools.knowledge_refs_chars（默认 2 万字），按专家 / 知识条目平均分配，超出截断并提示。
 */
class KnowledgeRefs
{
    /**
     * @return array{items: list<array{name: string, text: string, source: string}>, warnings: list<string>, missing: list<int>}
     */
    public function resolve(ToolDefinition $def, int $companyId): array
    {
        return $this->resolveIds($def->logic->knowledgeRefs, $companyId);
    }

    /**
     * 按专家库 id 取资料（工作流的「知识检索」节点直接用这个）。
     *
     * @param  list<int>  $ids
     * @return array{items: list<array{name: string, text: string, source: string}>, warnings: list<string>, missing: list<int>}
     */
    public function resolveIds(array $ids, int $companyId): array
    {
        if ($ids === [] || $companyId <= 0) {
            return ['items' => [], 'warnings' => [], 'missing' => []];
        }

        $experts = AiExpert::query()->visibleTo($companyId)
            ->where('status', AiExpert::STATUS_ACTIVE)
            ->whereIn('id', $ids)
            ->get()->keyBy('id');
        $missing = array_values(array_filter($ids, static fn (int $id): bool => ! $experts->has($id)));

        $knowledge = AiExpertKnowledge::query()
            ->whereIn('expert_id', $experts->keys()->all())
            ->where('status', AiExpertKnowledge::STATUS_READY)
            ->orderBy('expert_id')->orderBy('id')
            ->get(['id', 'expert_id', 'title', 'raw_text']);

        $budget = max(2000, (int) config('tools.knowledge_refs_chars', 20000));
        $count = max(1, $knowledge->count());
        $perItem = max(500, intdiv($budget, $count));

        $items = [];
        $truncated = 0;
        foreach ($knowledge as $k) {
            /** @var AiExpert $expert */
            $expert = $experts->get((int) $k->expert_id);
            $text = trim((string) $k->raw_text);
            if ($text === '') {
                continue;
            }
            if (mb_strlen($text) > $perItem) {
                $text = mb_substr($text, 0, $perItem).'…（已截断）';
                $truncated++;
            }
            $items[] = [
                'name' => $expert->name.' · '.trim((string) $k->title),
                'text' => $text,
                'source' => 'expert:'.$expert->id.'/knowledge:'.$k->id,
            ];
        }

        $warnings = [];
        if ($missing !== []) {
            $warnings[] = '有 '.count($missing).' 个引用的专家库不可用（已删除、停用或不属于本企业），本次未使用';
        }
        if ($truncated > 0) {
            $warnings[] = "参考资料过长，{$truncated} 篇已截断";
        }

        return ['items' => $items, 'warnings' => $warnings, 'missing' => $missing];
    }
}
