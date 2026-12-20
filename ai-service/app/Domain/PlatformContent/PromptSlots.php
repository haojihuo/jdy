<?php

namespace App\Domain\PlatformContent;

use App\Domain\Generation\Prompt\ArtifactsPrompt;
use App\Domain\Generation\Prompt\ClarifyPrompt;
use App\Domain\Generation\Prompt\ExpertClarifyPrompt;
use App\Domain\Generation\Prompt\ExpertModuleOutlinePrompt;
use App\Domain\Generation\Prompt\FieldsPrompt;
use App\Domain\Generation\Prompt\OutlinePrompt;
use App\Domain\Generation\Prompt\StagePrompt;
use App\Domain\Generation\Stage;
use Throwable;

/**
 * 平台后台 X4：提示词库「槽位」= PromptLibrary 里注册的阶段 / 变体（tests 会核对两边一致）。
 *
 * 槽位键：stage 或 stage.variant（URL 里用点，PromptLibrary 内部用冒号）。
 * placeholders：该槽位内置提示词读的字符串上下文键，库版本里可写成 {{key}}。
 * 「内置版」展示 = 用占位上下文（每个键的值就是 {{key}} 本身）渲染内置类，复制出来就是一份能直接用的模板。
 */
final class PromptSlots
{
    /** @var array<string, array{stage: Stage, variant: string, label: string, description: string, placeholders: list<string>, note?: string}> */
    private const META = [
        'clarify' => [
            'stage' => Stage::Clarify, 'variant' => '', 'label' => '需求澄清（通用）',
            'description' => '没有行业专家承接时：判断业务域、给模块清单、提澄清问题',
            'placeholders' => ['intent', 'supplement'],
        ],
        'clarify.expert' => [
            'stage' => Stage::Clarify, 'variant' => 'expert', 'label' => '需求澄清（行业专家）',
            'description' => '有专家承接时的澄清：模块清单、问题库来自知识包',
            'placeholders' => ['intent', 'supplement', 'persona'],
            'note' => '内置版的模块清单、问题库、已答摘要由知识包结构化拼接，库版本里无法用占位符复现；建议只改系统提示词，user 模板留空沿用内置。',
        ],
        'outline' => [
            'stage' => Stage::Outline, 'variant' => '', 'label' => '应用目录（通用）',
            'description' => '整棵栏目树一次生成',
            'placeholders' => ['intent', 'domain', 'app_name', 'modules_text', 'answers_text'],
        ],
        'outline.module' => [
            'stage' => Stage::Outline, 'variant' => 'module', 'label' => '应用目录（专家按模块）',
            'description' => '有专家时每个模块一次调用',
            'placeholders' => ['persona', 'intent', 'app_name', 'module_key', 'module_name', 'module_purpose', 'baseline_text', 'answers_text', 'sibling_modules_text'],
        ],
        'fields' => [
            'stage' => Stage::Fields, 'variant' => '', 'label' => '表单字段',
            'description' => '每张表单一次调用，生成字段清单',
            'placeholders' => ['app_name', 'form_name', 'purpose', 'node_type', 'siblings_text', 'answers_text', 'baseline_fields_text'],
        ],
        'artifacts' => [
            'stage' => Stage::Artifacts, 'variant' => '', 'label' => '审批 / 打印 / 数据流选型',
            'description' => '模型只选骨架并填参数，骨架来自模式库',
            'placeholders' => ['approval_menu', 'print_menu', 'data_flow_menu', 'app_name', 'flow_forms_text', 'forms_text', 'answers_text', 'hints_text', 'batch_text'],
        ],
    ];

    /** 试跑时没填的占位键用这些示例值 */
    private const SAMPLE = [
        'intent' => '我们是一家 50 人的机械加工厂，想做一套从客户下单到生产、发货、回款的管理系统',
        'supplement' => '',
        'persona' => '',
        'domain' => 'manufacturing',
        'app_name' => '生产经营管理',
        'modules_text' => "- 客户管理\n- 销售订单\n- 生产工单\n- 发货单\n- 回款登记",
        'answers_text' => '订单需要主管审批；发货单需要打印',
        'module_key' => 'sales_order',
        'module_name' => '销售订单',
        'module_purpose' => '记录客户订单与交期',
        'baseline_text' => '',
        'sibling_modules_text' => '客户管理、生产工单、发货单',
        'form_name' => '销售订单',
        'purpose' => '记录客户下的订单、交期与金额',
        'node_type' => 'form',
        'siblings_text' => '客户档案、生产工单、发货单',
        'baseline_fields_text' => '',
        'approval_menu' => "- single_approver：一级审批\n- two_level：两级审批",
        'print_menu' => '- standard_document：标准单据',
        'data_flow_menu' => '',
        'flow_forms_text' => '- 销售订单（sales_order）：客户、金额、交期、负责人',
        'forms_text' => '- 销售订单（sales_order）：客户、金额、交期、负责人',
        'hints_text' => '',
        'batch_text' => '',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::META);
    }

    public static function exists(string $slot): bool
    {
        return isset(self::META[$slot]);
    }

    /** 路由约束用：clarify|clarify\.expert|… */
    public static function routePattern(): string
    {
        return implode('|', array_map(static fn (string $k): string => preg_quote($k, '#'), self::keys()));
    }

    /** @return array{slot: string, stage: string, variant: string, label: string, description: string, placeholders: list<string>, note: ?string} */
    public static function meta(string $slot): array
    {
        $m = self::META[$slot];

        return [
            'slot' => $slot,
            'stage' => $m['stage']->value,
            'variant' => $m['variant'],
            'label' => $m['label'],
            'description' => $m['description'],
            'placeholders' => $m['placeholders'],
            'note' => $m['note'] ?? null,
        ];
    }

    public static function stage(string $slot): Stage
    {
        return self::META[$slot]['stage'];
    }

    public static function variant(string $slot): string
    {
        return self::META[$slot]['variant'];
    }

    /** PromptLibrary 注册表里的键（stage 或 stage:variant） */
    public static function libraryKey(string $slot): string
    {
        $v = self::variant($slot);

        return self::stage($slot)->value.($v !== '' ? ':'.$v : '');
    }

    public static function promptClass(string $slot): StagePrompt
    {
        return match ($slot) {
            'clarify' => new ClarifyPrompt,
            'clarify.expert' => new ExpertClarifyPrompt,
            'outline' => new OutlinePrompt,
            'outline.module' => new ExpertModuleOutlinePrompt,
            'fields' => new FieldsPrompt,
            'artifacts' => new ArtifactsPrompt,
        };
    }

    /**
     * 内置版（占位上下文渲染）：复制出来就是能用的模板。
     *
     * @return array{system: string, user: string, options: array<string, mixed>, error: ?string}
     */
    public static function builtin(string $slot): array
    {
        $ctx = [];
        foreach (self::META[$slot]['placeholders'] as $k) {
            $ctx[$k] = '{{'.$k.'}}';
        }

        return self::renderBuiltin($slot, $ctx);
    }

    /**
     * 用一组真实值渲染内置版（试跑用）。
     *
     * @param  array<string, string>  $vars
     * @return array{system: string, user: string, options: array<string, mixed>, error: ?string}
     */
    public static function builtinWith(string $slot, array $vars): array
    {
        return self::renderBuiltin($slot, self::context($slot, $vars));
    }

    /**
     * 试跑上下文：示例值 + 调用方给的值（只收本槽位登记的键、只收字符串）。
     *
     * @param  array<string, mixed>  $vars
     * @return array<string, string|int>
     */
    public static function context(string $slot, array $vars): array
    {
        $ctx = ['round' => 1, 'max_rounds' => 3];
        foreach (self::META[$slot]['placeholders'] as $k) {
            $v = $vars[$k] ?? null;
            $ctx[$k] = is_string($v) ? mb_substr($v, 0, 20000) : (self::SAMPLE[$k] ?? '');
        }

        return $ctx;
    }

    /** @return array{system: string, user: string, options: array<string, mixed>, error: ?string} */
    private static function renderBuiltin(string $slot, array $ctx): array
    {
        $prompt = self::promptClass($slot);
        try {
            return [
                'system' => $prompt->system($ctx),
                'user' => $prompt->user($ctx),
                'options' => $prompt->options($ctx),
                'error' => null,
            ];
        } catch (Throwable $e) {
            return ['system' => '', 'user' => '', 'options' => [], 'error' => '内置版需要真实生成上下文，无法单独展示（'.mb_substr($e->getMessage(), 0, 120).'）'];
        }
    }
}
