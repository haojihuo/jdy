<?php

namespace App\Docgen\Generate;

use App\Docgen\Rules\FieldCatalog;
use App\Docgen\Rules\FixedTargets;
use App\Docgen\Rules\RuleValidator;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * 按规则的字段对应，把一条来源记录（和它的一行）算成目标单据主表的值。
 * 不碰数据库、不调接口：给什么算什么，方便单独测试。
 *
 * 值的存法照平台前端提交的样子（vueweb …/runtime/instance.ts）：主表按字段 code 存，子表的行里按列 code 存。
 * 读的时候 code、id、name 都认（表单服务 FormSubmittedValueChecker::fieldKeys 也是这三个都认）。
 */
final class ValueMapper
{
    private const TEXT = ['input_text', 'textarea'];

    private const CHOICE = ['select', 'radio'];

    /**
     * @param  list<array<string, mixed>>  $mappings  规则里整理过的字段对应
     * @param  array<string, mixed>  $rootValues  来源记录的主表值
     * @param  array<string, mixed>|null  $row  按行生成时的这一行
     * @return array{values: array<string, mixed>, problems: list<string>, summary: list<array{label: string, text: string}>}
     */
    public function map(array $mappings, FieldCatalog $src, FieldCatalog $dst, array $rootValues, ?array $row, CarbonImmutable $now, array $covered = [], array $given = [], bool $draft = false): array
    {
        // $covered：由别的办法填的目标字段 id（按规则表匹配取来的），这里不当成「必填没配」
        // $given：[目标字段 id => 值]，要问平台才知道的值（实际办理人、固定的人和部门）由调用方先算好给进来
        $values = [];
        $problems = [];
        $summary = [];
        $mapped = [];

        foreach ($mappings as $m) {
            $target = $dst->get((string) ($m['target'] ?? ''));
            if ($target === null || ! $dst->isWritableRoot($target['id'])) {
                $problems[] = '目标表单改过了，有一个字段对应已经对不上，请管理员重新保存规则';

                continue;
            }
            $mapped[$target['id']] = true;
            $source = is_array($m['source'] ?? null) ? $m['source'] : [];
            $kind = (string) ($source['kind'] ?? '');

            if ($kind === 'member_dept') {
                // 要等别的字段都算完才知道是谁、再问平台他在哪个部门：由调用方（Planner）填
                continue;
            }
            if (FixedTargets::handles($kind) && ! isset($given[$target['id']])) {
                // 固定的人、部门没核实过（离职了等）：原因由调用方（Planner）写明，这里不再补一句「必填是空的」
                continue;
            }
            if ($kind === 'now') {
                // 和公式 EDATE、DATEDELTA 一个口径：先加月，没有那一天取当月最后一天；再加天
                $at = $now->addMonthsNoOverflow((int) ($source['add_months'] ?? 0))->addDays((int) ($source['add_days'] ?? 0));
                [$value, $problem] = $this->checkTarget($at->format($this->phpDateFormat($target['format'])), $target);
            } elseif ($kind === 'const') {
                [$value, $problem] = $this->checkTarget($source['value'] ?? null, $target);
            } elseif ($kind === 'finisher' || FixedTargets::handles($kind)) {
                [$value, $problem] = [$given[$target['id']] ?? null, null];
            } elseif ($kind === 'days') {
                $from = $src->get((string) ($source['from'] ?? ''));
                $to = $src->get((string) ($source['to'] ?? ''));
                if ($from === null || $to === null) {
                    $problems[] = "「{$target['label']}」要算的日期字段在来源表单里找不到了，请管理员重新保存规则";

                    continue;
                }
                [$value, $problem] = $this->daysBetween($this->read($rootValues, $from), $this->read($rootValues, $to), $from, $to);
            } else {
                $field = $src->get((string) ($source['field'] ?? ''));
                if ($field === null) {
                    $problems[] = "「{$target['label']}」的来源字段在来源表单里找不到了，请管理员重新保存规则";

                    continue;
                }
                [$value, $problem] = $this->fit($this->read($kind === 'row' ? ($row ?? []) : $rootValues, $field), $field, $target);
            }
            if ($problem !== null) {
                $problems[] = $problem;

                continue;
            }
            if ($value === null) {
                // 生成草稿时必填项空着可以：收到草稿的人补齐了才提交得了（页面提交时查必填）
                if ($target['required'] && ! $draft) {
                    $problems[] = "目标表单的必填字段「{$target['label']}」在来源里是空的";
                }

                continue;
            }

            $values[$target['code']] = $value;
            if (is_scalar($value)) {
                // 摘要给人在预览里认出「这是哪一张」：按行生成时，取自这一行的排前面（主表的值每一行都一样）
                $rank = $kind === 'row' ? 0 : ($kind === 'root' ? 1 : 2);
                $summary[] = ['rank' => $rank, 'label' => $target['label'], 'text' => $this->clip((string) $value, 60)];
            }
        }
        usort($summary, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']); // PHP 8 的 usort 是稳定的
        $summary = array_map(static fn (array $s): array => ['label' => $s['label'], 'text' => $s['text']], array_slice($summary, 0, 4));

        // 必填但规则里根本没配的（规则保存以后目标表单又加了必填字段）；生成草稿时由收到草稿的人补
        foreach ($draft ? [] : $dst->rootFields() as $f) {
            if ($f['required'] && $dst->isWritableRoot($f['id']) && ! isset($mapped[$f['id']]) && ! in_array($f['id'], $covered, true)) {
                $problems[] = "目标表单新增了必填字段「{$f['label']}」，规则里还没有配来源";
            }
        }

        return ['values' => $values, 'problems' => array_values(array_unique($problems)), 'summary' => $summary];
    }

    /** 一行是不是整行都空着（空行不生成） */
    public function rowIsEmpty(array $row): bool
    {
        foreach ($row as $value) {
            if (! $this->isEmpty($value)) {
                return false;
            }
        }

        return true;
    }

    /** 一行内容的摘要：键排好序再算，同样的内容永远是同一个值 */
    public function rowHash(array $row): string
    {
        return sha1((string) json_encode($this->canonical($row), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * 从来源记录里取子表的行。详情接口按子表字段的 id 分桶；id 取不到再试 code。
     *
     * @param  array<string, mixed>  $subformValues
     * @return list<array<string, mixed>>
     */
    public function rowsOf(array $subformValues, FieldCatalog $src, string $subformId): array
    {
        $subform = $src->get($subformId);
        $keys = array_unique(array_filter([$subformId, $subform['code'] ?? '']));
        foreach ($keys as $key) {
            if (isset($subformValues[$key]) && is_array($subformValues[$key])) {
                return array_values(array_filter($subformValues[$key], 'is_array'));
            }
        }

        return [];
    }

    /**
     * 从一袋值里取一个字段的值：先按 code，再按 id。
     *
     * @param  array{id: string, code: string}  $field
     */
    public function read(array $bag, array $field): mixed
    {
        foreach ([$field['code'], $field['id']] as $key) {
            if (array_key_exists($key, $bag)) {
                return $bag[$key];
            }
        }

        return null;
    }

    /**
     * 把来源字段的一个值变成能填进目标字段的样子，再照目标字段的限制查一遍。
     * 主表字段、子表里的列、从规则表取来的值都走这里。
     *
     * @return array{0: mixed, 1: string|null}  [值, 问题]；来源是空的时候两个都是 null
     */
    public function fit(mixed $raw, array $field, array $target): array
    {
        [$value, $problem] = $this->convert($raw, $field, $target);

        return $problem !== null ? [null, $problem] : $this->checkTarget($value, $target);
    }

    /**
     * 值已经是目标字段的样子了（固定值、生成时的时间、转换过的值），照目标字段的限制查：字数、选项、数字。
     *
     * @return array{0: mixed, 1: string|null}  [值, 问题]；值是空的时候两个都是 null
     */
    public function checkTarget(mixed $value, array $target): array
    {
        if ($this->isEmpty($value)) {
            return [null, null];
        }
        if ($target['max_length'] !== null && is_string($value) && $this->utf16Length($value) > $target['max_length']) {
            return [null, "「{$target['label']}」最多 {$target['max_length']} 个字，来源的内容超长了"];
        }
        if (in_array($target['type'], self::CHOICE, true) && $target['options'] !== [] && ! in_array((string) $value, $target['options'], true)) {
            return [null, "「{$target['label']}」没有「".$this->clip((string) $value, 20).'」这个选项'];
        }
        if (in_array($target['type'], RuleValidator::NUMERIC, true) && ! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric(trim($value)))) {
            return [null, "「{$target['label']}」是数字字段，来源的内容不是数字"];
        }

        return [$value, null];
    }

    /** @return array{0: mixed, 1: string|null} [值, 问题] */
    private function convert(mixed $raw, array $field, array $target): array
    {
        if ($this->isEmpty($raw)) {
            return [null, null];
        }
        $toText = in_array($target['type'], self::TEXT, true) || in_array($target['type'], self::CHOICE, true);
        if ($toText) {
            if (is_bool($raw) || ! is_scalar($raw)) {
                return [null, "「{$field['label']}」的内容不是一段文字，填不进「{$target['label']}」"];
            }
            $text = is_float($raw) ? rtrim(rtrim(sprintf('%.10F', $raw), '0'), '.') : (string) $raw;

            return [$text, null];
        }
        if (in_array($target['type'], RuleValidator::NUMERIC, true)) {
            return [$raw, null];
        }
        if ($target['type'] === 'date_time' && is_string($raw) && $field['format'] !== $target['format'] && $target['format'] !== '') {
            try {
                return [CarbonImmutable::parse($raw)->format($this->phpDateFormat($target['format'])), null];
            } catch (Throwable) {
                return [null, "「{$field['label']}」的日期认不出来，填不进「{$target['label']}」"];
            }
        }

        // 单选的成员 / 部门填进多选的：一个人变成只有一个人的名单
        if (in_array($target['type'], ['member_multi', 'department_multi'], true) && is_array($raw) && ! array_is_list($raw)) {
            return [[$raw], null];
        }

        // 成员、部门、图片、附件、日期：同类型原样带过去
        return [$raw, null];
    }

    /**
     * 两个日期差几天（to − from）。只看日期、不看时分；有一个空着就没有结果（不是 0）。
     *
     * @return array{0: int|null, 1: string|null} [天数, 问题]
     */
    private function daysBetween(mixed $from, mixed $to, array $fromField, array $toField): array
    {
        if ($this->isEmpty($from) || $this->isEmpty($to)) {
            return [null, null];
        }
        try {
            // 都按同一个时区的零点算，差出来就是整天数（不受夏令时影响）
            $a = CarbonImmutable::parse((string) $from, 'UTC')->startOfDay();
            $b = CarbonImmutable::parse((string) $to, 'UTC')->startOfDay();
        } catch (Throwable) {
            return [null, "「{$fromField['label']}」或「{$toField['label']}」的日期认不出来"];
        }

        return [(int) round(($b->getTimestamp() - $a->getTimestamp()) / 86400), null];
    }

    /** 设计器里的日期格式（YYYY-MM-DD HH:mm:ss 这一类）换成 PHP 的 */
    public function phpDateFormat(string $format): string
    {
        if ($format === '') {
            return 'Y-m-d';
        }

        return strtr($format, ['YYYY' => 'Y', 'MM' => 'm', 'DD' => 'd', 'HH' => 'H', 'mm' => 'i', 'ss' => 's']);
    }

    public function isEmpty(mixed $value): bool
    {
        return $value === null || $value === [] || (is_string($value) && trim($value) === '');
    }

    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(fn ($v) => $this->canonical($v), $value);
    }

    private function utf16Length(string $value): int
    {
        return intdiv(strlen(mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')), 2);
    }

    private function clip(string $text, int $max): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > $max ? mb_substr($text, 0, $max).'…' : $text;
    }
}
