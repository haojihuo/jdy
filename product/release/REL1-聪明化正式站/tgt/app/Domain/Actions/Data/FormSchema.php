<?php

namespace App\Domain\Actions\Data;

use App\Domain\Actions\ActionRefused;

/**
 * 一张已发布表单的字段定义（取自表单服务的当前定义，不是蓝图）。
 *
 * 判断口径照 overlay/newcube/services/forms-service/app/Jdy2Io/FieldCatalog.php（表格导入用的那一份）写，
 * 两处要保持一致：从对话里写数据和从表格里导数据，能写哪些字段、怎么校验应该是一样的。
 */
final class FormSchema
{
    private const WRITABLE = [
        'input_text', 'textarea', 'number', 'date_time', 'date_range', 'radio', 'checkbox', 'select', 'multi_select',
        'member_picker', 'member_multi', 'department_picker', 'department_multi', 'select_data',
    ];

    private const NOT_WRITABLE = [
        'serial_number' => '是系统自动编号的',
        'subform' => '是明细表，要打开记录逐行填写',
        'attachment' => '是附件，要打开记录上传',
        'image_upload' => '是图片，要打开记录上传',
        'rich_text' => '是图文内容，要打开记录编辑',
        'query' => '只是查询展示，不保存内容',
    ];

    /** @var array<string, array<string, mixed>> id => 字段 */
    private array $byId = [];

    /** @var array<string, array<string, mixed>> code => 主表字段 */
    private array $root = [];

    /** @param  array<int, mixed>  $fieldSchema */
    public function __construct(public readonly string $title, private readonly array $fieldSchema)
    {
        foreach ($fieldSchema as $field) {
            if (is_array($field) && trim((string) ($field['id'] ?? '')) !== '') {
                $this->byId[trim((string) $field['id'])] = $field;
            }
        }
        foreach ($this->byId as $field) {
            $code = self::code($field);
            if ($code === '' || str_contains($code, '.') || $this->insideSubform($field) || in_array((string) ($field['type'] ?? ''), ['tabs', 'divider'], true)) {
                continue;
            }
            $this->root[$code] ??= $field;
        }
    }

    /** 定义变没变：预览后表单改过字段，之前算好的值就不能再用 */
    public function fingerprint(): string
    {
        return sha1((string) json_encode($this->fieldSchema, JSON_UNESCAPED_UNICODE));
    }

    public static function code(array $field): string
    {
        $code = trim((string) ($field['code'] ?? ''));

        return $code !== '' ? $code : trim((string) ($field['name'] ?? ''));
    }

    public static function label(array $field): string
    {
        $label = trim((string) ($field['label'] ?? ''));

        return $label !== '' ? $label : '未命名字段';
    }

    /** @return array<string, array<string, mixed>> */
    public function fields(): array
    {
        return $this->root;
    }

    /** @return array<string, mixed>|null */
    public function byCode(string $code): ?array
    {
        return $this->root[$code] ?? null;
    }

    /**
     * 按用户说的名称找字段。完全一样的优先；没有时允许唯一的包含匹配；拿不准就问，不替用户猜。
     *
     * @return array<string, mixed>
     */
    public function resolve(string $name): array
    {
        $name = trim($name);
        $norm = static fn (string $s): string => mb_strtolower(preg_replace('/[\s\p{P}]+/u', '', $s) ?? $s);
        $target = $norm($name);
        if ($target === '') {
            throw ActionRefused::ask('没有听明白要看哪个字段，请说出字段的名称。');
        }

        $exact = array_values(array_filter($this->root, static fn (array $f): bool => $norm(self::label($f)) === $target));
        if (count($exact) === 1) {
            return $exact[0];
        }
        if (count($exact) > 1) {
            throw new ActionRefused("「{$this->title}」里有 ".count($exact)." 个都叫「{$name}」的字段，我分不清是哪一个，请到表单里直接修改。");
        }
        $near = array_values(array_filter($this->root, static function (array $f) use ($norm, $target): bool {
            $l = $norm(self::label($f));

            return $l !== '' && (str_contains($l, $target) || (mb_strlen($l) >= 2 && str_contains($target, $l)));
        }));
        if (count($near) === 1) {
            return $near[0];
        }

        $labels = $near !== [] ? $near : array_values($this->root);
        throw ActionRefused::ask("「{$this->title}」里没有叫「{$name}」的字段。"
            .($near !== [] ? '你是想说' : '现有字段：').implode('、', array_map(static fn (array $f): string => '「'.self::label($f).'」', array_slice($labels, 0, 12)))
            .($near !== [] ? '里的哪一个？' : (count($labels) > 12 ? ' 等。' : '。')));
    }

    /** 不能从对话里写的原因；能写返回 null */
    public function notWritable(array $field): ?string
    {
        $type = (string) ($field['type'] ?? '');

        return match (true) {
            isset(self::NOT_WRITABLE[$type]) => self::NOT_WRITABLE[$type],
            ! in_array($type, self::WRITABLE, true) => '不支持在对话里填写',
            $this->readonly($field) => '是只读的',
            self::isFormula($field) => '是自动计算的',
            $type === 'select_data' && ($field['specialSettings']['allowMultiple'] ?? false) === true => '可以关联多条记录，要打开记录选择',
            default => null,
        };
    }

    /** 哪些自动计算的字段用到了这些字段（公式按字段标题引用：[数量] * [单价]） */
    public function formulasUsing(array $codes): array
    {
        $labels = [];
        foreach ($codes as $code) {
            if (isset($this->root[$code])) {
                $labels[] = self::label($this->root[$code]);
            }
        }
        $out = [];
        foreach ($this->byId as $f) {
            if (! self::isFormula($f)) {
                continue;
            }
            $text = (string) ($f['specialSettings']['formulaText'] ?? '');
            foreach ($labels as $label) {
                if (str_contains($text, '['.$label.']')) {
                    $out[] = self::label($f);
                    break;
                }
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<string> 主表里全部自动计算的字段 */
    public function formulaLabels(): array
    {
        return array_values(array_map(self::label(...), array_filter($this->root, self::isFormula(...))));
    }

    /**
     * 必填但没有值的字段（被「关联属性」藏起来的、填不了的不算）。
     *
     * @param  array<string, mixed>  $values  code => 值
     * @return array{0: list<string>, 1: list<string>} [能在对话里补的, 只能打开表单填的]
     */
    public function missingRequired(array $values): array
    {
        $ask = [];
        $open = [];
        foreach ($this->root as $code => $f) {
            if (($f['required'] ?? false) !== true || ! self::blank($values[$code] ?? null) || $this->hiddenByRelation($f, $values)) {
                continue;
            }
            $type = (string) ($f['type'] ?? '');
            if ($type === 'serial_number' || $type === 'query' || self::isFormula($f)) {
                continue; // 系统会自己填
            }
            $this->notWritable($f) === null ? $ask[] = self::label($f) : $open[] = self::label($f);
        }

        return [$ask, $open];
    }

    /** 用来认记录的字段：前几个有内容意义的文本类字段 */
    public function identityFields(int $max = 2): array
    {
        $fields = array_values($this->root);
        usort($fields, static fn (array $a, array $b): int => ((int) ($a['order'] ?? 0)) <=> ((int) ($b['order'] ?? 0)));
        $score = static function (array $f): int {
            $label = self::label($f);
            $type = (string) ($f['type'] ?? '');
            if (! in_array($type, ['input_text', 'serial_number', 'member_picker', 'select_data', 'date_time', 'select', 'radio', 'number'], true)) {
                return 0;
            }

            return match (true) {
                preg_match('/(姓名|名称|标题|主题)$/u', $label) === 1 => 5,
                $type === 'serial_number' || preg_match('/(编号|单号|工号)$/u', $label) === 1 => 4,
                $type === 'input_text' => 3,
                $type === 'member_picker', $type === 'select_data' => 2,
                default => 1,
            };
        };
        $keyed = [];
        foreach ($fields as $i => $f) {
            if (($s = $score($f)) > 0) {
                $keyed[] = [$s, -$i, $f];
            }
        }
        usort($keyed, static fn (array $a, array $b): int => [$b[0], $b[1]] <=> [$a[0], $a[1]]);

        return array_map(static fn (array $k): array => $k[2], array_slice($keyed, 0, $max));
    }

    public static function blank(mixed $v): bool
    {
        return $v === null || $v === [] || (is_string($v) && trim($v) === '');
    }

    /** @return list<array{label: string, value: string}> 去掉已停用的选项 */
    public static function options(array $field): array
    {
        $settings = is_array($field['specialSettings'] ?? null) ? $field['specialSettings'] : [];
        $retired = array_map('strval', array_filter(is_array($settings['retiredOptionValues'] ?? null) ? $settings['retiredOptionValues'] : [], 'is_scalar'));
        $out = [];
        foreach (self::allOptions($field) as $opt) {
            if (! in_array($opt['value'], $retired, true)) {
                $out[] = $opt;
            }
        }

        return $out;
    }

    /** @return list<array{label: string, value: string}> 含已停用的（显示旧值、按旧值查找时用） */
    public static function allOptions(array $field): array
    {
        $out = [];
        foreach (is_array($field['specialSettings']['options'] ?? null) ? $field['specialSettings']['options'] : [] as $opt) {
            if (! is_array($opt)) {
                continue;
            }
            $label = trim((string) ($opt['label'] ?? ''));
            $value = isset($opt['value']) && is_scalar($opt['value']) && trim((string) $opt['value']) !== '' ? (string) $opt['value'] : $label;
            if ($label !== '' || $value !== '') {
                $out[] = ['label' => $label !== '' ? $label : $value, 'value' => $value];
            }
        }

        return $out;
    }

    public static function dateFormat(array $field): string
    {
        $fmt = trim((string) ($field['specialSettings']['format'] ?? ''));

        return in_array($fmt, ['YYYY-MM', 'YYYY-MM-DD', 'YYYY-MM-DD HH:mm', 'YYYY-MM-DD HH:mm:ss'], true) ? $fmt : 'YYYY-MM-DD';
    }

    public static function textMaxLength(array $field): ?int
    {
        if ((string) ($field['type'] ?? '') !== 'input_text') {
            return null;
        }
        $raw = is_array($field['specialSettings'] ?? null) ? ($field['specialSettings']['maxLength'] ?? 50) : 50;

        return is_numeric($raw) && (int) $raw > 0 ? (int) $raw : null;
    }

    public static function isFormula(array $field): bool
    {
        return trim((string) ($field['specialSettings']['formulaText'] ?? '')) !== '';
    }

    /** 存储值 → 给人看的文字 */
    public static function display(array $field, mixed $value): string
    {
        if (self::blank($value)) {
            return '';
        }
        $labels = [];
        foreach (self::allOptions($field) as $o) {
            $labels[$o['value']] = $o['label'];
        }
        if ((string) ($field['type'] ?? '') === 'select_data' && is_array($value)) {
            $rows = array_is_list($value) ? $value : [$value];

            return implode('、', array_map(static function (mixed $r): string {
                $snap = is_array($r['displaySnapshot'] ?? null) ? array_filter($r['displaySnapshot'], static fn ($v): bool => is_scalar($v) && trim((string) $v) !== '') : [];

                return (string) (array_values($snap)[0] ?? '已关联的记录');
            }, $rows));
        }
        $one = static function (mixed $v) use ($labels): string {
            if (is_bool($v)) {
                return $v ? '是' : '否';
            }
            if (is_scalar($v)) {
                return $labels[(string) $v] ?? (string) $v;
            }
            foreach (['name', 'label', 'title'] as $k) {
                if (is_array($v) && isset($v[$k]) && is_scalar($v[$k])) {
                    return (string) $v[$k];
                }
            }

            return '';
        };
        $text = is_array($value) && array_is_list($value)
            ? implode((string) ($field['type'] ?? '') === 'date_range' ? ' 至 ' : '、', array_filter(array_map($one, $value), static fn (string $s): bool => $s !== ''))
            : $one($value);

        return mb_strlen($text) > 200 ? mb_substr($text, 0, 200).'…' : $text;
    }

    /** 根到自己的标题用「.」连起来（「选择数据」的显示字段按这个路径存） */
    public function displayPath(array $field): string
    {
        $parts = [];
        $cur = $field;
        for ($i = 0; $cur !== null && $i < 32; $i++) {
            $label = trim((string) ($cur['label'] ?? '')) ?: self::code($cur);
            if ($label !== '') {
                array_unshift($parts, $label);
            }
            $cur = $this->byId[trim((string) ($cur['parentId'] ?? ''))] ?? null;
        }

        return implode('.', $parts);
    }

    private function hiddenByRelation(array $field, array $values): bool
    {
        $rel = is_array($field['relationConfig'] ?? null) ? $field['relationConfig'] : null;
        if ($rel === null || ($rel['enabled'] ?? false) !== true) {
            return false;
        }
        $source = $this->byId[trim((string) ($rel['sourceFieldId'] ?? $rel['sourceFieldKey'] ?? ''))] ?? null;
        if ($source === null) {
            return false;
        }
        $current = $values[self::code($source)] ?? null;
        $expected = $rel['value'] ?? null;
        if (is_array($current)) {
            return ! in_array((string) $expected, array_map('strval', array_filter($current, 'is_scalar')), true);
        }

        return trim((string) ($current ?? '')) !== trim((string) ($expected ?? ''));
    }

    private function readonly(array $field): bool
    {
        $cur = $field;
        for ($i = 0; $cur !== null && $i < 32; $i++) {
            if (($cur['readonly'] ?? false) === true) {
                return true;
            }
            $cur = $this->byId[trim((string) ($cur['parentId'] ?? ''))] ?? null;
        }

        return false;
    }

    private function insideSubform(array $field): bool
    {
        $cur = $this->byId[trim((string) ($field['parentId'] ?? ''))] ?? null;
        for ($i = 0; $cur !== null && $i < 32; $i++) {
            if ((string) ($cur['type'] ?? '') === 'subform') {
                return true;
            }
            $cur = $this->byId[trim((string) ($cur['parentId'] ?? ''))] ?? null;
        }

        return false;
    }
}
