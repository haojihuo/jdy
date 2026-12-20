<?php

namespace App\Domain\Expert;

/**
 * 判断两张表单说的是不是同一样东西。
 *
 * 多位专家各带一份行业蓝本，「客户档案」「客户信息」「客户主体」其实是一张表。合并目录时
 * 认不出来，用户就会看到三张客户表，录三遍。
 *
 * 判得偏保守：只把「档案 / 台账 / 信息」这类后缀当成同义，业务单据必须同名才算同一张 ——
 * 错合并会丢掉一张真正需要的表，比多出一张更难发现。
 */
final class FormConcept
{
    /** 基础资料常见的后缀，去掉之后剩下的就是「管的是什么」 */
    private const SUFFIXES = ['登记表', '信息表', '档案', '信息', '台账', '台帐', '资料', '主体', '清单', '登记', '管理', '列表', '目录', '总表', '库', '表'];

    public static function fold(string $name): string
    {
        $folded = mb_strtolower(trim($name));

        return (string) preg_replace('/[\s_\-\x{3000}（）()、,，.。\/《》「」]+/u', '', $folded);
    }

    /** 「客户档案」→「客户」 */
    public static function base(string $name): string
    {
        $base = self::fold($name);

        do {
            $before = $base;

            foreach (self::SUFFIXES as $suffix) {
                // 至少留两个字，否则「档案管理」会被剥空
                if (str_ends_with($base, $suffix) && mb_strlen($base) - mb_strlen($suffix) >= 2) {
                    $base = mb_substr($base, 0, mb_strlen($base) - mb_strlen($suffix));

                    break;
                }
            }
        } while ($base !== $before);

        return $base;
    }

    /**
     * @param  array<string, mixed>  $a  需含 name，可含 key、node_type
     * @param  array<string, mixed>  $b
     * @param  bool  $useKey  蓝本里的 key 是人起的，key 相同且一个名字包含另一个（物料 / 物料与产品）也算；模型现编的 key 不行
     */
    public static function same(array $a, array $b, bool $useKey = false): bool
    {
        $nameA = self::fold((string) ($a['name'] ?? ''));
        $nameB = self::fold((string) ($b['name'] ?? ''));

        if ($nameA === '' || $nameB === '') {
            return false;
        }

        if ($nameA === $nameB) {
            return true;
        }

        // 走审批的是业务单据，「采购申请」和「采购申请登记」可能就是两张
        if (self::isFlow($a) || self::isFlow($b)) {
            return false;
        }

        $baseA = self::base($nameA);
        $baseB = self::base($nameB);

        if ($baseA === $baseB) {
            return true;
        }

        return $useKey
            && (string) ($a['key'] ?? '') !== ''
            && (string) ($a['key'] ?? '') === (string) ($b['key'] ?? '')
            && (str_contains($baseA, $baseB) || str_contains($baseB, $baseA));
    }

    /**
     * 指向这张资料表的字段，标签通常长什么样：「客户」「客户名称」「所属客户」。
     *
     * @return array<int, string> 已 fold
     */
    public static function referenceLabels(string $formName): array
    {
        $base = self::base($formName);

        if (mb_strlen($base) < 2) {
            return [];
        }

        return [$base, $base.'名称', '所属'.$base, '关联'.$base, '选择'.$base, $base.'全称'];
    }

    /** @param array<string, mixed> $form */
    public static function isFlow(array $form): bool
    {
        return (string) ($form['node_type'] ?? 'form') === 'flow_form';
    }
}
