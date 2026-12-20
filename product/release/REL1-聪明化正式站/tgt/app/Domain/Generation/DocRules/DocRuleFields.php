<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Plan\PlanDiff;
use App\Domain\Generation\Plan\ReferenceIndex;

/**
 * 单据生成规则用到的字段知识：哪些项能当来源、哪些能被填、两种类型能不能对上、按名字怎么认「同一项」。
 *
 * 类型口径照抄平台的 docgen-service（RuleValidator::compatible / FieldCatalog），不自己发明：
 * 本地认为能对上的，平台保存规则时也一定认；平台不认的这里先拦下，免得同步到一半被退回。
 */
final class DocRuleFields
{
    /** 不装数据的类型：不能当来源，也不能被填 */
    public const NON_DATA = ['divider', 'tabs', 'subform', 'query'];

    /** 平台自己生成值的类型：不能被填 */
    public const AUTO = ['serial_number'];

    public const TEXT = ['input_text', 'textarea'];

    public const CHOICE = ['select', 'radio'];

    public const NUMERIC = ['number', 'currency', 'percent'];

    public const MEMBER = ['member_picker', 'member_multi'];

    /** 能转成一段文字的来源类型 */
    public const SCALAR = ['input_text', 'textarea', 'serial_number', 'select', 'radio', 'number', 'currency', 'percent', 'date_time'];

    /** 生成条件里能比「等于 / 不等于」的类型 */
    public const COMPARABLE = ['input_text', 'textarea', 'serial_number', 'select', 'radio', 'number', 'currency', 'percent'];

    /** 能填固定值的目标类型 */
    public const CONST_TARGETS = ['input_text', 'textarea', 'select', 'radio', 'number', 'currency', 'percent'];

    /** 能被回写的类型（平台 FieldCatalog::WRITEBACK_TYPES） */
    public const WRITEBACK_TYPES = ['input_text', 'textarea', 'number', 'select', 'radio', 'date_time'];

    public const OPS = ['eq', 'ne', 'empty', 'not_empty', 'gt', 'gte', 'lt', 'lte'];

    public const ORDERED_OPS = ['gt', 'gte', 'lt', 'lte'];

    /** 平台 RuleValidator::compatible 的同一套 */
    public static function compatible(string $sourceType, string $targetType): bool
    {
        if (in_array($targetType, self::TEXT, true)) {
            return in_array($sourceType, self::SCALAR, true);
        }
        if (in_array($targetType, self::CHOICE, true)) {
            return in_array($sourceType, self::CHOICE, true) || $sourceType === 'input_text';
        }
        if (in_array($targetType, self::NUMERIC, true)) {
            return in_array($sourceType, self::NUMERIC, true);
        }
        if ($targetType === 'member_multi') {
            return in_array($sourceType, self::MEMBER, true);
        }
        if ($targetType === 'department_multi') {
            return in_array($sourceType, ['department_picker', 'department_multi'], true);
        }

        return $sourceType !== '' && $sourceType === $targetType;
    }

    /**
     * 两项能不能对上：类型对得上；「从别的单选」的两项还要指向同一张单据（平台只比类型，选到别的单里去就是错的数据）。
     *
     * @param  array<string, mixed>  $source
     * @param  array<string, mixed>  $target
     */
    public static function fits(array $source, array $target): bool
    {
        if (! self::compatible((string) ($source['type'] ?? ''), (string) ($target['type'] ?? ''))) {
            return false;
        }
        if (($target['type'] ?? '') === 'select_data') {
            $a = (string) ($source['specialSettings']['__targetFormKey'] ?? '');
            $b = (string) ($target['specialSettings']['__targetFormKey'] ?? '');

            return $a !== '' && $a === $b;
        }

        return true;
    }

    /** @param list<array<string, mixed>> $fields @return array<string, array<string, mixed>> id => field */
    public static function byId(array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (is_array($f) && isset($f['id']) && (string) $f['id'] !== '') {
                $out[(string) $f['id']] = $f;
            }
        }

        return $out;
    }

    /**
     * 主表里装数据的项（挂在标签页等别的容器下的也算主表，和平台 FieldCatalog 一致）。
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    public static function root(array $fields): array
    {
        $byId = self::byId($fields);

        return array_values(array_filter($fields, static fn (array $f): bool => self::parentSubform($f, $byId) === null
            && ! in_array((string) ($f['type'] ?? ''), self::NON_DATA, true)));
    }

    /** @param list<array<string, mixed>> $fields @return list<array<string, mixed>> 主表上的明细（子表） */
    public static function subforms(array $fields): array
    {
        $byId = self::byId($fields);

        return array_values(array_filter($fields, static fn (array $f): bool => ($f['type'] ?? '') === 'subform' && self::parentSubform($f, $byId) === null));
    }

    /** @param list<array<string, mixed>> $fields @return list<array<string, mixed>> 一张明细里装数据的列 */
    public static function columnsOf(array $fields, string $subformId): array
    {
        return array_values(array_filter($fields, static fn (array $f): bool => (string) ($f['parentId'] ?? '') === $subformId
            && ! in_array((string) ($f['type'] ?? ''), self::NON_DATA, true)));
    }

    /** @param array<string, mixed> $f @param array<string, array<string, mixed>> $byId 所在明细的 id；主表项为 null */
    public static function parentSubform(array $f, array $byId): ?string
    {
        $parent = (string) ($f['parentId'] ?? '');

        return $parent !== '' && ($byId[$parent]['type'] ?? '') === 'subform' ? $parent : null;
    }

    /** 能被规则填：主表装数据的项，不是流水号 @param array<string, mixed> $f */
    public static function writable(array $f): bool
    {
        return ! in_array((string) ($f['type'] ?? ''), [...self::NON_DATA, ...self::AUTO], true);
    }

    /** 公式项（值由页面算）：自动对应时不往里填 @param array<string, mixed> $f */
    public static function formula(array $f): bool
    {
        $s = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];

        return trim((string) ($s['formulaText'] ?? '')) !== '' || ($s['defaultMode'] ?? null) === 'formula';
    }

    /** 选项（平台存的是标题，见 ChoiceLiterals） @param array<string, mixed> $f @return list<string> */
    public static function options(array $f): array
    {
        $out = [];
        foreach (is_array($f['specialSettings']['options'] ?? null) ? $f['specialSettings']['options'] : [] as $o) {
            $label = is_array($o) ? trim((string) ($o['value'] ?? $o['label'] ?? '')) : trim((string) $o);
            if ($label !== '') {
                $out[] = $label;
            }
        }

        return $out;
    }

    /**
     * 按引用（id / code / 名字）找一项。名字先一字不差，再按「同一个意思」（「店名」=「门店名称」）。
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>|null
     */
    public static function find(array $fields, mixed $ref): ?array
    {
        $ref = \App\Support\Text::trim((string) $ref, " 「」\"'");
        if ($ref === '') {
            return null;
        }
        foreach (['id', 'code', 'label'] as $key) {
            $hits = array_values(array_filter($fields, static fn (array $f): bool => (string) ($f[$key] ?? '') === $ref));
            if (count($hits) === 1) {
                return $hits[0];
            }
        }
        $fold = ReferenceIndex::fold($ref);
        $hits = array_values(array_filter($fields, static fn (array $f): bool => ReferenceIndex::fold((string) ($f['label'] ?? '')) === $fold
            || PlanDiff::sameMeaning((string) ($f['label'] ?? ''), $ref)));

        return count($hits) === 1 ? $hits[0] : null;
    }

    /** 单据名去掉「单 / 表 / 记录」这类尾巴，留下业务词（「整改单」→「整改」） */
    public static function stem(string $formName): string
    {
        $s = (string) preg_replace('/(登记表|记录表|申请单|登记|记录|单据|台账|清单|报告|通知单|单|表)$/u', '', trim($formName));

        return mb_strlen($s) >= 2 ? $s : trim($formName);
    }
}
