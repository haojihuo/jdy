<?php

namespace App\Tools\Definition;

use App\Tools\Workflow\WorkflowSpec;

/**
 * 工具的处理逻辑。
 *
 *  mode = prompt  主路径：system + 用户模板（{{key}} 占位）交给大模型，图片类入参自动作为多模态内容附上
 *  mode = ocr     标准证照走腾讯专用识别接口，输出键固定（见 Capabilities\TencentOcr::TEMPLATES）
 *  mode = workflow  把处理拆成多步：logic.workflow = 节点 + 连线（见 Workflow\WorkflowSpec）。
 *                   其中每个大模型节点的 config 就是一份 mode = prompt 的 ToolLogic。
 *  mode = hazard  隐患识别：照片和说明交给专用的隐患识别服务，入参、出参固定（见 Capabilities\HazardApi）
 *
 *  model_tier：auto（有图片→vision，否则 fast）/ fast / thinking / vision
 */
final class ToolLogic
{
    public const MODES = ['prompt', 'ocr', 'workflow', 'hazard'];

    public const TIERS = ['auto', 'fast', 'thinking', 'vision'];

    /**
     * @param  list<array{inputs: array<string, mixed>, outputs: array<string, mixed>}>  $examples
     * @param  list<array{name: string, text: string}>  $knowledge  工具自带的参考资料（随定义走）
     * @param  list<int>  $knowledgeRefs  引用的企业专家库（ai_experts.id）：运行时按企业隔离取其已编译知识，资料名随依据一起返回（第三批）
     */
    public function __construct(
        public readonly string $mode = 'prompt',
        public readonly string $system = '',
        public readonly string $template = '',
        public readonly array $examples = [],
        public readonly array $knowledge = [],
        public readonly string $modelTier = 'auto',
        public readonly ?float $temperature = null,
        public readonly ?string $ocrTemplate = null,
        public readonly array $knowledgeRefs = [],
        public readonly ?WorkflowSpec $workflow = null,
    ) {}

    /** 工作流要拿工具的输入输出一起校验，所以由 ToolDefinition 解析好再挂上来 */
    public function withWorkflow(WorkflowSpec $workflow): self
    {
        return new self(mode: 'workflow', workflow: $workflow);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $errors
     */
    public static function fromArray(array $raw, array &$errors): self
    {
        $mode = trim((string) ($raw['mode'] ?? 'prompt'));
        if (! in_array($mode, self::MODES, true)) {
            $errors[] = "处理方式「{$mode}」不支持";
            $mode = 'prompt';
        }
        $tier = trim((string) ($raw['model_tier'] ?? 'auto'));
        if (! in_array($tier, self::TIERS, true)) {
            $errors[] = "效果档位「{$tier}」不支持";
            $tier = 'auto';
        }

        $examples = [];
        foreach ((array) ($raw['examples'] ?? []) as $i => $ex) {
            if (! is_array($ex) || ! is_array($ex['inputs'] ?? null) || ! is_array($ex['outputs'] ?? null)) {
                $errors[] = '第 '.($i + 1).' 个示例缺少 inputs / outputs';

                continue;
            }
            $examples[] = ['inputs' => $ex['inputs'], 'outputs' => $ex['outputs']];
        }
        if (count($examples) > 8) {
            $errors[] = '示例最多 8 组';
        }

        $knowledge = [];
        $knowledgeChars = 0;
        foreach ((array) ($raw['knowledge'] ?? []) as $i => $k) {
            if (! is_array($k)) {
                continue;
            }
            $text = trim((string) ($k['text'] ?? ''));
            if ($text === '') {
                continue;
            }
            $knowledgeChars += mb_strlen($text);
            $knowledge[] = ['name' => trim((string) ($k['name'] ?? ('资料 '.($i + 1)))), 'text' => $text];
        }
        if ($knowledgeChars > 60000) {
            $errors[] = '参考资料合计不能超过 6 万字';
        }

        $knowledgeRefs = [];
        foreach ((array) ($raw['knowledge_refs'] ?? []) as $ref) {
            $id = is_array($ref) ? (int) ($ref['id'] ?? $ref['expert_id'] ?? 0) : (int) $ref;
            if ($id > 0 && ! in_array($id, $knowledgeRefs, true)) {
                $knowledgeRefs[] = $id;
            }
        }
        if (count($knowledgeRefs) > 5) {
            $errors[] = '最多引用 5 个专家库';
        }

        $ocrTemplate = isset($raw['ocr_template']) ? trim((string) $raw['ocr_template']) : null;
        if ($mode === 'ocr' && ($ocrTemplate === null || $ocrTemplate === '')) {
            $errors[] = '标准证照识别必须指定证照类型';
        }

        $temperature = isset($raw['temperature']) && is_numeric($raw['temperature'])
            ? max(0.0, min(1.0, (float) $raw['temperature']))
            : null;

        return new self(
            mode: $mode,
            system: trim((string) ($raw['system'] ?? '')),
            template: trim((string) ($raw['template'] ?? '')),
            examples: $examples,
            knowledge: $knowledge,
            modelTier: $tier,
            temperature: $temperature,
            ocrTemplate: $ocrTemplate !== '' ? $ocrTemplate : null,
            knowledgeRefs: $knowledgeRefs,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        if ($this->mode === 'workflow') {
            return ['mode' => 'workflow', 'workflow' => $this->workflow?->toArray() ?? ['nodes' => [], 'edges' => []]];
        }
        if ($this->mode === 'hazard') {
            // 没有提示词、档位这些可调的东西
            return ['mode' => 'hazard'];
        }

        return array_filter([
            'mode' => $this->mode,
            'system' => $this->system,
            'template' => $this->template,
            'examples' => $this->examples,
            'knowledge' => $this->knowledge,
            'model_tier' => $this->modelTier,
            'temperature' => $this->temperature,
            'ocr_template' => $this->ocrTemplate,
            'knowledge_refs' => $this->knowledgeRefs,
        ], static fn ($v): bool => $v !== null && $v !== '' && $v !== []);
    }
}
