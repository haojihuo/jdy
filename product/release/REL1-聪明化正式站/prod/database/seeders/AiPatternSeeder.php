<?php

namespace Database\Seeders;

use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\PlatformContent\PatternValidator;
use App\Models\AiPattern;
use Illuminate\Database\Seeder;

/**
 * 把内置骨架写进 ai_pattern_library。
 *
 * 代码里已经有一份内置兜底，这里再入库是为了让运维能改：调一下审批层级的措辞、
 * 加一种本行业特有的单据版式，不用发版。code 是稳定编码，重复执行只更新不新增。
 */
class AiPatternSeeder extends Seeder
{
    /** @var array<string, array{0: string, 1: string}> code => [关键词, 分类] */
    public const APPROVAL_META = [
        'single_approver' => ['一级审批', 'approval'],
        'two_level' => ['两级审批', 'approval'],
        'owner_then_leader' => ['负责人审批', 'approval'],
        'owner_then_safety' => ['安全会签', 'safety'],
        'owner_safety_leader' => ['安全三级', 'safety'],
        'owner_safety_workshop_plant' => ['作业票四级', 'safety'],
        'safety_confirm_only' => ['安全确认', 'safety'],
        'dept_then_main' => ['上报主要负责人', 'safety'],
        'amount_threshold' => ['金额分级', 'approval'],
    ];

    /** @var array<string, array{0: string, 1: string}> */
    public const PRINT_META = [
        'standard_document' => ['单据', 'document'],
        'simple_record' => ['档案', 'document'],
        'work_permit' => ['作业票', 'safety'],
        'inspection_checklist' => ['检查表', 'safety'],
        'detail_label' => ['标签', 'label'],
    ];

    public function run(): void
    {
        $this->seed(AiPattern::KIND_APPROVAL_FLOW, PatternCatalog::builtinApproval(), self::APPROVAL_META);
        $this->seed(AiPattern::KIND_PRINT_TEMPLATE, PatternCatalog::builtinPrint(), self::PRINT_META);
    }

    /**
     * @param  array<string, array>  $patterns
     * @param  array<string, array{0: string, 1: string}>  $meta  code => [关键词, 分类]
     */
    private function seed(string $kind, array $patterns, array $meta): void
    {
        $sort = 0;

        foreach ($patterns as $code => $pattern) {
            $row = self::row($kind, $code, $pattern, $meta, $sort += 10);
            // 与平台后台「模式库」保存时同一份校验（X4）：内置骨架写坏了在 seed 时就报出来
            PatternValidator::assertValid($row);

            AiPattern::updateOrCreate(['code' => $code], $row);
        }
    }

    /**
     * 内置骨架对应的入库行（平台后台「恢复内置」也用它）。
     *
     * @param  array<string, mixed>  $pattern
     * @param  array<string, array{0: string, 1: string}>  $meta
     * @return array<string, mixed>
     */
    public static function row(string $kind, string $code, array $pattern, array $meta, int $sort): array
    {
        [$keyword, $category] = $meta[$code] ?? [$pattern['name'], 'general'];

        return [
            'kind' => $kind,
            'code' => $code,
            'name' => $pattern['name'],
            'category' => $category,
            'description' => $pattern['description'] ?? '',
            'skeleton_json' => $pattern['skeleton'],
            'param_schema' => null,
            'keywords' => [$keyword],
            'sort_order' => $sort,
            'is_active' => true,
        ];
    }

    /**
     * 内置骨架的元数据（关键词、分类）。
     *
     * @return array<string, array<string, array{0: string, 1: string}>>  kind => code => [关键词, 分类]
     */
    public static function builtinMeta(): array
    {
        return [
            AiPattern::KIND_APPROVAL_FLOW => self::APPROVAL_META,
            AiPattern::KIND_PRINT_TEMPLATE => self::PRINT_META,
        ];
    }
}
