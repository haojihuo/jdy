<?php

namespace App\Tools\Binding;

use App\Models\AiTool;
use App\Models\AiToolVersion;
use App\Tools\Definition\ParamSpec;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;

/**
 * 企业已发布的小工具清单，给 AI 生成系统的修改流（bind_ai_tool）用：
 * 模型看的是菜单文字，补丁器拿的是定义；两边必须同源，否则模型挑了一个补丁器不认的工具。
 *
 * 只列企业共享（visibility=company）且已发布的：私有工具挂到表单上别人用不了。
 */
class ToolCatalog
{
    /**
     * @return array<int, array{id: int, name: string, description: string, category: string, version: int, definition: ToolDefinition, has_judgement: bool}>  以 id 为键
     */
    public function forCompany(int $companyId): array
    {
        if ($companyId <= 0) {
            return [];
        }
        $out = [];
        $tools = AiTool::query()
            ->where('company_id', $companyId)
            ->where('status', AiTool::STATUS_PUBLISHED)
            ->where('visibility', AiTool::VISIBILITY_COMPANY)
            ->where('version', '>', 0)
            ->orderBy('name')
            ->get();
        foreach ($tools as $tool) {
            $raw = AiToolVersion::definitionOf($tool->id, (int) $tool->version);
            if ($raw === null) {
                continue;
            }
            try {
                $def = ToolDefinition::fromArray($raw);
            } catch (ToolDefinitionException) {
                continue;
            }
            $out[(int) $tool->id] = [
                'id' => (int) $tool->id,
                'name' => (string) $tool->name,
                'description' => (string) $tool->description,
                'category' => (string) $tool->category,
                'version' => (int) $tool->version,
                'definition' => $def,
                'has_judgement' => $def->hasJudgementOutput(),
            ];
        }

        return $out;
    }

    /**
     * 写进提示词的菜单：每个工具一段，列入参 / 出参的 key 与类型，模型照着填 bind_ai_tool。
     *
     * @param  array<int, array<string, mixed>>  $tools  forCompany 的返回
     */
    public static function promptText(array $tools): string
    {
        if ($tools === []) {
            return '';
        }
        $lines = [];
        foreach ($tools as $t) {
            /** @var ToolDefinition $def */
            $def = $t['definition'];
            $inputs = implode('、', array_map(
                static fn (ParamSpec $p): string => $p->key.'（'.$p->label.'·'.$p->typeLabel().($p->required ? '·必填' : '').'）',
                $def->inputs,
            ));
            $outputs = $def->dynamicOutputs
                ? '出参由挂载时的目标字段决定（dynamic），outputs 里每项给 targetFieldId 即可，paramKey 任取不重复的英文'
                : implode('、', array_map(
                    static fn (ParamSpec $p): string => $p->key.'（'.$p->label.'·'.$p->typeLabel().($p->judgement ? '·判断类' : '').'）',
                    $def->outputs,
                ));
            $lines[] = "- toolId={$t['id']}「{$t['name']}」：{$t['description']}\n  入参：{$inputs}\n  出参：{$outputs}";
        }

        return implode("\n", $lines);
    }
}
