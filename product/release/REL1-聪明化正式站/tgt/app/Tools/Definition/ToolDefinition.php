<?php

namespace App\Tools\Definition;

use App\Tools\Capabilities\HazardApi;
use App\Tools\Capabilities\TencentOcr;
use App\Tools\Workflow\WorkflowSpec;

/**
 * 一个工具的完整定义 = 入参[] + 出参[] + 处理逻辑。
 *
 * 草稿（ai_tools.draft）和发布快照（ai_tool_versions.definition）都是它的数组形态；
 * 保存前 / 发布前 / 运行前都经 fromArray 校验一遍，错误一次报全。
 *
 * dynamic_outputs = true：出参不在工具里写死，挂到表单时由勾选的目标字段注入（「图片智能提取」这类通用工具）。
 */
final class ToolDefinition
{
    /**
     * @param  list<ParamSpec>  $inputs
     * @param  list<ParamSpec>  $outputs
     */
    public function __construct(
        public readonly array $inputs,
        public readonly array $outputs,
        public readonly ToolLogic $logic,
        public readonly bool $dynamicOutputs = false,
        /** 入参 / 出参涉及姓名、证件号、联系方式等个人信息：运行前要求企业已授权「允许个人信息处理」（业务方案 §7.2） */
        public readonly bool $personalData = false,
    ) {}

    /**
     * @param  array<string, mixed>  $raw
     *
     * @throws ToolDefinitionException
     */
    public static function fromArray(array $raw): self
    {
        $errors = [];

        $inputs = [];
        $seen = [];
        foreach ((array) ($raw['inputs'] ?? []) as $i => $p) {
            if (! is_array($p)) {
                continue;
            }
            $spec = ParamSpec::fromArray($p, '入参 '.($i + 1), $errors);
            if ($spec !== null) {
                if (isset($seen[$spec->key])) {
                    $errors[] = "入参标识「{$spec->key}」重复";
                }
                $seen[$spec->key] = true;
                $inputs[] = $spec;
            }
        }
        if ($inputs === []) {
            $errors[] = '至少要有一个入参';
        }
        if (count($inputs) > 20) {
            $errors[] = '入参最多 20 个';
        }

        $dynamic = (bool) ($raw['dynamic_outputs'] ?? false);
        $outputs = [];
        foreach ((array) ($raw['outputs'] ?? []) as $i => $p) {
            if (! is_array($p)) {
                continue;
            }
            $spec = ParamSpec::fromArray($p, '出参 '.($i + 1), $errors, true);
            if ($spec !== null) {
                if (isset($seen[$spec->key])) {
                    $errors[] = "出参标识「{$spec->key}」与其它参数重复";
                }
                $seen[$spec->key] = true;
                $outputs[] = $spec;
            }
        }
        if ($outputs === [] && ! $dynamic) {
            $errors[] = '至少要有一个出参（或勾选「出参由挂载时的目标字段决定」）';
        }
        if (count($outputs) > 60) {
            $errors[] = '出参最多 60 个';
        }

        $rawLogic = is_array($raw['logic'] ?? null) ? $raw['logic'] : [];
        $logic = ToolLogic::fromArray($rawLogic, $errors);

        if ($logic->mode === 'workflow') {
            if ($dynamic) {
                $errors[] = '工作流方式要在结束节点里给每个输出指定来源，不能设为「出参由挂载时的目标字段决定」';
            }
            $spec = WorkflowSpec::fromArray(is_array($rawLogic['workflow'] ?? null) ? $rawLogic['workflow'] : [], $inputs, $outputs, $errors);
            if ($spec !== null) {
                $logic = $logic->withWorkflow($spec);
            }
        } elseif ($logic->mode === 'ocr') {
            $template = $logic->ocrTemplate ?? '';
            if (! isset(TencentOcr::TEMPLATES[$template])) {
                $errors[] = "证照类型「{$template}」不支持";
            } else {
                $imageInputs = array_values(array_filter($inputs, static fn (ParamSpec $p): bool => $p->isImage()));
                if ($imageInputs === []) {
                    $errors[] = '标准证照识别需要一个图片类入参';
                }
                $allowed = array_keys(TencentOcr::TEMPLATES[$template]['outputs']);
                foreach ($outputs as $o) {
                    if (! in_array($o->key, $allowed, true)) {
                        $errors[] = "证照「".TencentOcr::TEMPLATES[$template]['label']."」没有「{$o->key}」这个输出项，可选：".implode(' / ', $allowed);
                    }
                }
                if ($dynamic) {
                    $errors[] = '标准证照识别的输出项固定，不能设为动态出参';
                }
            }
        } elseif ($logic->mode === 'hazard') {
            self::checkHazard($inputs, $outputs, $dynamic, $errors);
        } else {
            // prompt 模式：模板引用的 {{key}} 必须是已定义入参
            preg_match_all('/\{\{\s*([a-z][a-z0-9_]*)\s*\}\}/', $logic->template, $m);
            $inputKeys = array_map(static fn (ParamSpec $p): string => $p->key, $inputs);
            foreach (array_unique($m[1] ?? []) as $ref) {
                if (! in_array($ref, $inputKeys, true)) {
                    $errors[] = "处理说明里引用了不存在的入参 {{{$ref}}}";
                }
            }
        }

        if ($errors !== []) {
            throw new ToolDefinitionException(array_values(array_unique($errors)));
        }

        return new self($inputs, $outputs, $logic, $dynamic, (bool) ($raw['personal_data'] ?? false));
    }

    /**
     * 隐患识别：入参、出参只能从识别服务给的那几项里挑（名称可以改，标识和类型不能改）。
     *
     * @param  list<ParamSpec>  $inputs
     * @param  list<ParamSpec>  $outputs
     * @param  list<string>  $errors
     */
    private static function checkHazard(array $inputs, array $outputs, bool $dynamic, array &$errors): void
    {
        if ($dynamic) {
            $errors[] = '隐患识别的输出项固定，不能设为动态出参';
        }
        $has = [];
        foreach ($inputs as $p) {
            $known = HazardApi::INPUTS[$p->key] ?? null;
            if ($known === null) {
                $errors[] = "隐患识别没有「{$p->key}」这个输入项，可选：".implode(' / ', array_keys(HazardApi::INPUTS));
            } elseif (! in_array($p->type, $known[1], true)) {
                $errors[] = "隐患识别的输入项「{$known[0]}」类型只能是：".implode(' / ', array_map(static fn (string $t): string => ParamSpec::TYPE_LABELS[$t] ?? $t, $known[1]));
            }
            $has[$p->key] = true;
        }
        if (! isset($has['photos']) && ! isset($has['description'])) {
            $errors[] = '隐患识别至少要有「现场照片」或「现场说明」一个输入项';
        }
        foreach ($outputs as $o) {
            $known = HazardApi::OUTPUTS[$o->key] ?? null;
            if ($known === null) {
                $errors[] = "隐患识别没有「{$o->key}」这个输出项，可选：".implode(' / ', array_keys(HazardApi::OUTPUTS));

                continue;
            }
            if ($o->type !== $known[1]) {
                $errors[] = "隐患识别的输出项「{$known[0]}」类型只能是「".(ParamSpec::TYPE_LABELS[$known[1]] ?? $known[1]).'」';
            }
            foreach ($o->item as $col) {
                $knownCol = HazardApi::HAZARD_COLUMNS[$col->key] ?? null;
                if ($knownCol === null) {
                    $errors[] = "隐患明细里没有「{$col->key}」这一列，可选：".implode(' / ', array_keys(HazardApi::HAZARD_COLUMNS));
                } elseif ($col->type !== $knownCol[1]) {
                    $errors[] = "隐患明细的「{$knownCol[0]}」一列类型只能是「".(ParamSpec::TYPE_LABELS[$knownCol[1]] ?? $knownCol[1]).'」';
                }
            }
        }
    }

    /** 挂载时把目标字段注入成出参（dynamic_outputs 工具），或在非动态工具上按绑定裁剪出参子集 */
    public function withOutputs(array $outputs): self
    {
        return new self($this->inputs, $outputs, $this->logic, false, $this->personalData);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $out = [
            'inputs' => array_map(static fn (ParamSpec $p): array => $p->toArray(), $this->inputs),
            'outputs' => array_map(static fn (ParamSpec $p): array => $p->toArray(), $this->outputs),
            'logic' => $this->logic->toArray(),
            'dynamic_outputs' => $this->dynamicOutputs,
        ];
        if ($this->personalData) {
            $out['personal_data'] = true;
        }

        return $out;
    }

    public function hasFileInput(): bool
    {
        foreach ($this->inputs as $p) {
            if ($p->isFile()) {
                return true;
            }
        }

        return false;
    }

    public function input(string $key): ?ParamSpec
    {
        foreach ($this->inputs as $p) {
            if ($p->key === $key) {
                return $p;
            }
        }

        return null;
    }

    public function hasImageInput(): bool
    {
        foreach ($this->inputs as $p) {
            if ($p->isImage()) {
                return true;
            }
        }

        return false;
    }

    /** 出参里有没有判断类（L3/L4）：有的话挂载默认锁版本、不允许直接写入 */
    public function hasJudgementOutput(): bool
    {
        foreach ($this->outputs as $p) {
            if ($p->judgement) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string, bool> key → 是否判断类 */
    public function judgementMap(): array
    {
        $out = [];
        foreach ($this->outputs as $p) {
            $out[$p->key] = $p->judgement;
        }

        return $out;
    }

    /** 和模型沟通时的出参概要（给提示词与错误信息用） */
    public function outputSummary(): string
    {
        return implode('；', array_map(
            static fn (ParamSpec $p): string => "{$p->label}（{$p->typeLabel()}".($p->enum !== [] ? '：'.implode(' / ', $p->enum) : '').')',
            $this->outputs,
        ));
    }
}
