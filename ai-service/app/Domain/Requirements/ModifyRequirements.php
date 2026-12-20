<?php

namespace App\Domain\Requirements;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 对话修改里的硬要求：一轮修改（或一份方案）一个实例。
 *
 * 顺序：换掉 options_from → 试应用模型的操作 → 核对结果 → 第一次不合格带着具体错误打回 → 还不合格就补几条操作改对 → 在回复里说清楚。
 * 补的也是 ModifyOps 词汇里的操作，走同一个 BlueprintPatcher，所以版本、撤回、「改了什么」的展示都不用另写。
 */
final class ModifyRequirements
{
    private bool $redone = false;

    /** @var list<array<string, mixed>> */
    public array $results = [];

    /** @var array<string, array{0: string, 1: string, 2: ?string}> 「已做成」那句话 → [表单名, 字段名, 要改成的类型]，给 confirm() 对蓝本 */
    private array $lineRefs = [];

    /**
     * @param  bool  $canRedo  后面还有没有模型可以重做；「同意方案」时没有，直接由程序改对
     */
    public function __construct(public readonly array $set, private readonly bool $canRedo = true) {}

    /** 第一次不合格才打回。返回 true 表示这次应当把错误交给模型 */
    public function shouldRedo(): bool
    {
        if (! $this->canRedo || $this->redone) {
            return false;
        }

        return $this->redone = true;
    }

    /**
     * 把操作里的 options_from 换成真实选项；选项太多要关联基础资料表的，在前面补一条建表操作。
     *
     * @param  array<int, mixed>  $ops
     * @return array{ops: list<array<string, mixed>>, errors: list<string>}
     */
    public function resolve(Blueprint $blueprint, array $ops): array
    {
        $enforcer = $this->enforcer($blueprint);
        $errors = [];
        $out = [];
        $added = [];

        foreach ($ops as $op) {
            if (! is_array($op)) {
                continue;
            }

            foreach (array_keys($op) as $k) {
                if (is_string($k) && str_starts_with($k, '__')) {
                    unset($op[$k]);
                }
            }

            $bases = [];
            $formKey = is_scalar($op['formKey'] ?? null) ? (string) $op['formKey'] : '';

            if (is_array($op['set'] ?? null)) {
                $label = null;

                foreach ($blueprint->fields($formKey) as $f) {
                    if ((string) ($f['id'] ?? '') === (string) (is_scalar($op['fieldId'] ?? null) ? $op['fieldId'] : '')) {
                        $label = (string) ($f['label'] ?? '');

                        // 只说了选项来源、原来又不是选择控件：补上「下拉」，不然选项没处放
                        if ((isset($op['set']['options_from']) || isset($op['set']['optionsFrom'])) && ! isset($op['set']['type']) && ! FieldTypeVocabulary::supportsOptions((string) ($f['type'] ?? ''))) {
                            $op['set']['type'] = 'select';
                        }
                    }
                }
                $op['set'] = $enforcer->resolveNode($op['set'], $errors, $bases, $formKey, $label);
            }
            if (is_array($op['field'] ?? null)) {
                $op['field'] = $enforcer->resolveNode($op['field'], $errors, $bases, $formKey);
            }
            if (is_array($op['fields'] ?? null)) {
                $op['fields'] = array_map(fn ($f) => is_array($f) ? $enforcer->resolveNode($f, $errors, $bases) : $f, $op['fields']);
            }

            foreach ($bases as $key => $base) {
                if (! isset($added[$key])) {
                    $added[$key] = true;
                    $out[] = self::baseOp($blueprint, $base, $formKey);
                }
            }
            $out[] = $op;
        }

        return ['ops' => $out, 'errors' => $errors];
    }

    /**
     * 核对改完之后的蓝图。
     *
     * @param  list<string>  $touched  这次动过字段的表单
     * @param  list<string>  $added  这次新建、字段还没生成的表单（它们的要求留给字段阶段核对）
     * @param  array<string, mixed>  $selection
     * @return array{errors: list<string>, ops: list<array<string, mixed>>, lines: list<string>, missing: list<string>}
     */
    public function verify(Blueprint $after, array $touched, array $added, array $selection): array
    {
        $enforcer = $this->enforcer($after);
        $out = ['errors' => [], 'ops' => [], 'lines' => [], 'missing' => []];
        $this->results = [];
        $bases = [];

        foreach ($this->set['items'] as $item) {
            $targets = $this->targets($item, $after, $touched, $selection);

            if ($targets === null) {
                // 字段不存在。新建的表单还没生成字段，留给字段阶段；其余只在用户明说「加」时才补
                if ($added !== [] || ! $this->hasGeneratedForms($after)) {
                    continue;
                }
                $this->addMissing($item, $after, $selection, $enforcer, $bases, $out);

                continue;
            }

            if (is_string($targets)) {
                $out['missing'][] = $targets;

                continue;
            }

            foreach ($targets as [$key, $i]) {
                $field = $after->fields($key)[$i];
                $verdict = $enforcer->judge($item, $field, $key);
                $formName = (string) ($after->findColumn($key)['name'] ?? $key);
                $out['errors'] = [...$out['errors'], ...array_map(static fn (string $e): string => $e.'（formKey='.$key.'，fieldId='.$field['id'].'）', $verdict['errors'])];

                if ($verdict['base'] !== null && ! isset($bases[$verdict['base']['key']])) {
                    $bases[$verdict['base']['key']] = true;
                    $out['ops'][] = self::baseOp($after, $verdict['base'], $key);
                }
                if ($verdict['set'] !== []) {
                    $out['ops'][] = ['op' => 'update_field', 'formKey' => $key, 'fieldId' => (string) $field['id'], 'set' => $verdict['set']];
                }
                if ($verdict['line'] !== '') {
                    $out['lines'][] = '「'.$formName.'」的'.$verdict['line'];
                    $this->lineRefs['「'.$formName.'」的'.$verdict['line']] = [$formName, (string) $field['label'], isset($verdict['set']['type']) ? (string) $verdict['set']['type'] : null];
                }
                $out['missing'] = [...$out['missing'], ...$verdict['missing']];
                $this->results[] = ['form' => $formName, 'field' => (string) $field['label'], 'line' => $verdict['line'], 'missing' => $verdict['missing'], 'fixed' => $verdict['set'] !== [], 'quote' => $item['quote']];
            }
        }

        $this->floating($after, $touched, $out);
        $out['lines'] = array_values(array_unique($out['lines']));
        $out['missing'] = array_values(array_unique($out['missing']));

        return $out;
    }

    /**
     * 复测 F8 · S1：这一轮的弱提示里有没点明表的「拍照 / 上传附件」，模型却在两张以上的表里各新加了一个图片 / 附件项。
     * 客户原话点了两张以上的表、或说了「都 / 每张 / 所有」的不算。返回给模型的修改意见；没有问题是 null。
     */
    public function spread(Blueprint $before, Blueprint $after, string $instruction): ?string
    {
        $types = [];

        foreach ($this->set['hints'] ?? [] as $hint) {
            if (($hint['form'] ?? null) === null && in_array($hint['control'] ?? null, ['image', 'attachment'], true)) {
                $types[$hint['control'] === 'image' ? 'image_upload' : 'attachment'] = (string) ($hint['scene'] ?? $hint['field'] ?? '');
            }
        }

        if ($types === [] || preg_match('/都|各|每张|每个表|所有|全部/u', $instruction) === 1) {
            return null;
        }

        $named = 0;

        foreach ($after->formColumns() as $column) {
            $named += str_contains($instruction, (string) ($column['name'] ?? '')) && (string) ($column['name'] ?? '') !== '' ? 1 : 0;
        }
        if ($named >= 2) {
            return null;
        }

        foreach ($types as $type => $said) {
            $forms = [];

            foreach ($after->formColumns() as $column) {
                $key = (string) ($column['key'] ?? '');
                $old = array_map('strval', array_column($before->fields($key), 'id'));

                foreach ($after->fields($key) as $f) {
                    if (($f['type'] ?? '') === $type && ! in_array((string) ($f['id'] ?? ''), $old, true)) {
                        $forms[$key] = '「'.(string) ($column['name'] ?? $key).'」';
                    }
                }
            }

            if (count($forms) >= 2) {
                return '客户这句（'.mb_substr($said, 0, 40).'）没有点明是哪张表，只能加到最相关的那一张表；这次在'.implode('、', array_slice($forms, 0, 6)).'都新加了'.($type === 'image_upload' ? '图片' : '附件').'项。只留最相关的那一张，其余的不要加。';
            }
        }

        return null;
    }

    /**
     * 复测 F10 · S1（会话 74 自测）：解析器已经不把「水压低于0.2MPa的拍照项」当名字，模型却还是照抄成字段名「水压低于0.2MPa」。
     * 这一轮新加的图片 / 附件项、名字里带阈值条件的：程序改成「主语 + 异常照片 / 附件」（水压异常照片），条件留给填单的人看。
     * 客户亲口用引号 / 「叫 X」起的名（硬要求里的）不动。
     *
     * @return list<array<string, mixed>> update_field 改名操作
     */
    public function thresholdNames(Blueprint $before, Blueprint $after): array
    {
        $named = array_flip(array_map(static fn (array $i): string => (string) ($i['field'] ?? ''), $this->set['items'] ?? []));
        $ops = [];
        foreach ($after->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $old = array_flip(array_map('strval', array_column($before->fields($key), 'id')));
            $labels = array_flip(array_map(static fn (array $f): string => (string) ($f['label'] ?? ''), $after->fields($key)));
            foreach ($after->fields($key) as $f) {
                $label = (string) ($f['label'] ?? '');
                $type = (string) ($f['type'] ?? '');
                if (isset($old[(string) ($f['id'] ?? '')]) || isset($named[$label]) || ! in_array($type, ['image_upload', 'attachment'], true) || ! RequirementParser::threshold($label)) {
                    continue;
                }
                $subject = (string) preg_replace('/(?:低于|高于|大于|小于|超过|超出|不足|少于|多于|不到|不满|达到|等于|≥|≤|>=|<=|>|<|\d).*$/u', '', $label);
                $subject = trim((string) preg_replace('/^(?:当|如果|若|在)/u', '', $subject));
                $name = ($subject !== '' ? mb_substr($subject, 0, 8) : '').'异常'.($type === 'image_upload' ? '照片' : '附件');
                if (isset($labels[$name])) {
                    $name = ($subject !== '' ? mb_substr($subject, 0, 8) : '').'超限'.($type === 'image_upload' ? '照片' : '附件');
                }
                if (isset($labels[$name])) {
                    continue;
                }
                $labels[$name] = true;
                $ops[] = ['op' => 'update_field', 'formKey' => $key, 'fieldId' => (string) $f['id'], 'set' => ['label' => $name]];
            }
        }

        return $ops;
    }

    /** 这一轮有没有说得足够清楚、系统里也对得上字段的要求（模型这时还反问，就该打回） */
    public function isClear(Blueprint $blueprint, array $selection): bool
    {
        foreach ($this->set['items'] as $item) {
            if (is_array($this->targets($item, $blueprint, [], $selection))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 复测 F8 · S1：「按您点名的」只能说白名单硬要求（明确起名 + 确定的表）。这一轮一条都没有时，把这类说法换成「按您说的」。
     */
    public static function unclaim(string $reply, ?self $requirements): string
    {
        if ($reply === '' || ($requirements !== null && $requirements->set['items'] !== [])) {
            return $reply;
        }

        return (string) preg_replace(['/按(?:照)?(?:您|你)点(?:了)?名(?:要)?的(?:要求)?/u', '/(?:您|你)点(?:了)?名(?:要)?的/u'], ['按您说的', '您提到的'], $reply);
    }

    /** 接在 AI 回复后面的说明 */
    public static function appendTo(string $reply, array $verified): string
    {
        $parts = [];

        if ($verified['lines'] !== []) {
            $parts[] = count($verified['lines']) === 1 ? $verified['lines'][0].'。' : "- ".implode("\n- ", array_slice($verified['lines'], 0, 12));
        }
        if ($verified['missing'] !== []) {
            $parts[] = (count($verified['missing']) === 1 ? '' : "还差这些：\n- ").implode("\n- ", array_slice($verified['missing'], 0, 6));
        }

        return $parts === [] ? $reply : trim($reply)."\n\n".implode("\n\n", $parts);
    }

    // ---------- 内部 ----------

    private function enforcer(Blueprint $blueprint): RequirementEnforcer
    {
        return new RequirementEnforcer($this->set['tables'], FieldsStageRequirements::formsOf($blueprint));
    }

    /**
     * 一条要求指的是哪些字段。
     *
     * @return list<array{0: string, 1: int}>|string|null  string = 说不清是哪一个（给用户的话），null = 没有这个字段
     */
    private function targets(array $item, Blueprint $blueprint, array $touched, array $selection): array|string|null
    {
        $found = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');
            $fields = $blueprint->fields($key);

            foreach (RequirementEnforcer::match($item, $fields) as $i) {
                $found[] = [$key, $i, Names::score($item['field'], (string) $fields[$i]['label']), (string) ($column['name'] ?? $key), (string) $fields[$i]['label']];
            }
        }

        $narrow = static function (array $found, callable $keep): array {
            $kept = array_values(array_filter($found, $keep));

            return $kept !== [] ? $kept : $found;
        };
        $strip = static fn (array $found): array => array_map(static fn (array $f): array => [$f[0], $f[1]], $found);

        // 用户点名的表单 / 圈中的表单是硬条件：那里没有就是没有，不能跑到别的表里去改
        if ($item['form'] !== null) {
            $named = array_filter($blueprint->formColumns(), static fn (array $c): bool => RequirementEnforcer::formMatches($item, (string) ($c['name'] ?? '')));

            if ($named !== []) {
                $keys = array_column($named, 'key');
                $found = array_values(array_filter($found, static fn (array $f): bool => in_array($f[0], $keys, true)));
            }
        }

        $scope = self::scopeKeys($blueprint, $selection);

        if ($scope !== []) {
            $found = array_values(array_filter($found, static fn (array $f): bool => in_array($f[0], $scope, true)));
        }
        if ($found === []) {
            return null;
        }

        $selectedIds = ($selection['kind'] ?? '') === 'field' ? array_map('strval', array_filter((array) ($selection['ids'] ?? []), 'is_scalar')) : [];

        if ($selectedIds !== []) {
            $found = $narrow($found, static fn (array $f): bool => in_array((string) $blueprint->fields($f[0])[$f[1]]['id'], $selectedIds, true));
        }

        $best = max(array_column($found, 2));
        $found = $narrow($found, static fn (array $f): bool => $f[2] === $best);

        if (count($found) === 1) {
            return $strip($found);
        }

        // 好几张表都有：模型动了哪张就核对哪张
        $hit = array_values(array_filter($found, static fn (array $f): bool => in_array($f[0], $touched, true)));

        if ($hit !== []) {
            return $strip($hit);
        }

        return '「'.$item['field'].'」在这些地方都有：'.implode('、', array_slice(array_map(static fn (array $f): string => '「'.$f[3].'」的「'.$f[4].'」', $found), 0, 6)).'。告诉我改哪一个。';
    }

    /** @return list<string> 选区覆盖的表单 */
    private static function scopeKeys(Blueprint $blueprint, array $selection): array
    {
        $formKey = is_scalar($selection['formKey'] ?? null) ? (string) $selection['formKey'] : '';

        if ($formKey !== '') {
            return [$formKey];
        }
        if (($selection['kind'] ?? '') !== 'column') {
            return [];
        }

        $ids = array_map('strval', array_filter((array) ($selection['ids'] ?? []), 'is_scalar'));

        return array_values(array_map(
            static fn (array $c): string => (string) $c['key'],
            array_filter($blueprint->formColumns(), static fn (array $c): bool => in_array((string) $c['key'], $ids, true) || in_array((string) ($c['parent_key'] ?? ''), $ids, true)),
        ));
    }

    private function hasGeneratedForms(Blueprint $blueprint): bool
    {
        foreach ($blueprint->formColumns() as $c) {
            if ($blueprint->fields((string) $c['key']) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * 要求里点了名、蓝本里却没有的字段。
     *
     * 复测 F6 · S1：以前在这里替模型补一条 add_field、再把「用户要求加字段」塞回修复环逼模型去加，
     * 解析一错（「在不合格」「围堵单里」）就真的造出字段，或者回复说「已做成」而蓝本里根本没有。
     * 现在解析结果只用来核对已经存在的字段：没有的只照实问一句，不打回、不代加、不说「已做成」。
     */
    private function addMissing(array $item, Blueprint $after, array $selection, RequirementEnforcer $enforcer, array &$bases, array &$out): void
    {
        // 复测 F7 · S1：明确起名又说了「加」（「『复检结论』加到终检及批决定里」）也要核对；光点名、没说控件也没说加的不管
        if ($item['control'] === null && $item['source'] === null && $item['options'] === [] && ! ($item['add'] ?? false)) {
            return;
        }
        // 复测 F8 · S1（白名单）：硬要求都带着确定的表；没有表的（旧数据）不追问、不递回、不列「没做成」
        if ($item['form'] === null || ($item['bind'] ?? false)) {
            return;
        }
        // 复测 F19（HK19 · S-A4）：「报表再加一列「平均施工金额」」加的是报表的列，不是单据上的项——不追着要在单据上加
        $ctx = (string) $item['quote'];
        foreach ((array) ($this->set['texts'] ?? []) as $t) {
            if (is_string($t) && (string) $item['field'] !== '' && str_contains($t, (string) $item['field'])) {
                $ctx .= '｜'.$t;
            }
        }
        if (preg_match('/报表|统计|汇总|图表/u', $ctx) === 1 && preg_match('/一列|列/u', $ctx) === 1) {
            return;
        }

        $forms = array_values(array_filter($after->formColumns(), static fn (array $c): bool => $after->fields((string) $c['key']) !== []));
        $named = array_values(array_filter($forms, static fn (array $c): bool => RequirementEnforcer::formMatches($item, (string) ($c['name'] ?? ''))));
        $form = count($named) === 1 ? $named[0] : null;

        // 复测 F6 · S1：程序不替模型加字段（以前直接塞 add_field，「在不合格」「围堵单里」就是这么被加上的）。
        // 这里的 item 已经过 RequirementParser::gate()，只剩客户完整点名的（「加一个复选框叫已复核」「『X』」）：
        // 只把原话递回给模型看一眼，加不加由它按原话判断；最后还没有，照实列进「没做成」
        $out['errors'][] = '客户原话「'.mb_substr((string) $item['quote'], 0, 60).'」点名要「'.$item['field'].'」'.($form !== null ? '（在「'.$form['name'].'」）' : '')
            .'，改完的系统里没有这一项。原话确实是要新加这一项就用 add_field 加上（名字照原话），不是就不要加。';
        $out['missing'][] = '「'.$item['field'].'」这次没有加上'.($form === null ? '，告诉我加在哪张表里，我再加。' : '，要在「'.$form['name'].'」里加的话再跟我说一声。');
    }

    /**
     * 「已做成…」只能对蓝本里真有的字段说（复测 F6 · S1）：拿最后落地的蓝本再对一遍，对不上的从「做成了」里拿掉，改成照实说没做成。
     *
     * @param  array{errors: list<string>, ops: list<array<string, mixed>>, lines: list<string>, missing: list<string>}  $verified
     * @return array{errors: list<string>, ops: list<array<string, mixed>>, lines: list<string>, missing: list<string>}
     */
    public function confirm(Blueprint $final, array $verified): array
    {
        $byName = [];

        foreach ($final->formColumns() as $column) {
            foreach ($final->fields((string) ($column['key'] ?? '')) as $f) {
                $byName[(string) ($column['name'] ?? '')][(string) ($f['label'] ?? '')] = (string) ($f['type'] ?? '');
            }
        }

        $lines = [];

        foreach ($verified['lines'] as $line) {
            $ref = $this->lineRefs[$line] ?? null;
            $type = $ref !== null ? ($byName[$ref[0]][$ref[1]] ?? null) : null;

            if ($ref === null || ($type !== null && ($ref[2] === null || $ref[2] === $type))) {
                $lines[] = $line;

                continue;
            }
            $verified['missing'][] = '「'.$ref[0].'」里没有「'.$ref[1].'」，这一处没有改成。';
            $this->results = array_values(array_filter($this->results, static fn (array $r): bool => ! ($r['form'] === $ref[0] && $r['field'] === $ref[1])));
        }

        $verified['lines'] = $lines;
        $verified['missing'] = array_values(array_unique($verified['missing']));

        return $verified;
    }

    /** 没说是哪个字段的「做个下拉，选项用附件里的」：看模型有没有真的用上附件 */
    private function floating(Blueprint $after, array $touched, array &$out): void
    {
        foreach ($this->set['floating'] as $item) {
            if ($item['source'] === null || ($item['control'] !== null && ! RequirementParser::isChoice($item['control'])) || $this->set['items'] !== []) {
                continue;
            }

            $used = [];

            foreach ($touched as $key) {
                foreach ($after->fields($key) as $f) {
                    if (is_array($from = $f['specialSettings']['__optionsFrom'] ?? null)) {
                        $used[] = '「'.($after->findColumn($key)['name'] ?? $key).'」的「'.$f['label'].'」已做成下拉，选项 '.$from['count'].' 个，来自'.AttachmentTables::cite($from);
                    }
                }
            }

            if ($used !== []) {
                $out['lines'] = [...$out['lines'], ...$used];

                continue;
            }

            $columns = AttachmentTables::describeColumns($this->set['tables']);

            if ($touched !== []) {
                $out['errors'][] = '用户要一个选项来自附件的下拉，但你改的字段没有用 options_from。'.($columns !== '' ? '可以引用的列：'.$columns.'。' : '');
            }
            $out['missing'][] = $columns !== ''
                ? '选项还没有从附件里取：我没听出是哪个字段、用哪一列。'.$columns.'。告诉我对应关系就行。'
                : '附件里没有读到表格数据，选项还没取到；请确认已上传，最好是 Excel 或 CSV。';
        }
    }

    private static function baseOp(Blueprint $blueprint, array $base, string $from): array
    {
        return [
            'op' => 'add_form', 'key' => $base['key'], 'name' => $base['name'], 'nodeType' => 'form',
            'parentKey' => FieldsStageRequirements::baseParent($blueprint, $from),
            'purpose' => $base['purpose'], 'fields' => $base['fields'], '__ready' => true,
            'because' => '选项太多，下拉放不下，需要一张基础资料表来选',
        ];
    }
}
