<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 自动配字段对应：目标单据的每一项，在来源单据里找「同一项」带过去。
 *
 * 按把握从大到小：
 *  1. 名字一样（折叠空格标点后）或同义（「店名」=「门店名称」，PlanDiff::sameMeaning）；
 *  2. 存储 code 一样；
 *  3. 目标的名字 = 来源单据的业务词 + 来源那一项（整改单的「巡检备注」← 巡检单的「备注」）；
 *  4. 目标是「××单号 / 来源编号」这种文字项 ← 来源的流水号；
 * 每一步都要类型对得上（DocRuleFields::fits，口径同平台）；「从别的单选」的两项要指向同一张单据。
 * 按明细一行一张时，先在那张明细的列里找（kind = row），找不到再找主表。
 *
 * 不往这些项里填：流水号、公式项、指回来源单据本身的「关联××单」（平台填不进去）、客户说了不用带的。
 * 目标上的状态项（「整改状态」）有「待…」选项时填这个起始值，不从来源抄（来源的「已完成」抄过来就错了）。
 */
final class DocRuleMapper
{
    private const STATUS = '/(状态|进度|阶段)$/u';

    private const SERIAL_REF = '/(单号|编号|单据号)$/u';

    /** 生成那一刻就是它的日期 */
    private const NOW_DATE = '/^(申请|下达|发现|登记|填报|填写|提交|创建|生成|通知|下发|发起|上报|报告)(日期|时间)$/u';

    /**
     * @param  array<string, mixed>  $rule  已 normalize、已 prune
     * @return array<string, mixed>
     */
    public static function autoMap(Blueprint $bp, array $rule): array
    {
        $source = (string) $rule['source'];
        $target = (string) $rule['target'];
        $src = $bp->fields($source);
        $dst = $bp->fields($target);
        $srcRoot = DocRuleFields::root($src);
        $rowCols = $rule['split'] === 'row' ? DocRuleFields::columnsOf($src, (string) $rule['row_subform']) : [];
        $stem = DocRuleFields::stem(DocRules::formName($bp, $source));
        $skip = array_flip($rule['no_carry']);

        // 客户亲口说的留着；自动的每次重新对（字段改过、加过都能跟上）
        $mappings = array_values(array_filter($rule['mappings'], static fn (array $m): bool => ($m['by'] ?? '') === 'chat'));
        $taken = array_flip(array_column($mappings, 'target'));
        $used = [];

        foreach (DocRuleFields::root($dst) as $to) {
            $tid = (string) $to['id'];
            if (isset($taken[$tid]) || isset($skip[$tid]) || ! DocRuleFields::writable($to) || DocRuleFields::formula($to)) {
                continue;
            }
            // 指回来源单据本身的选择项：平台没法填（生成出来的单子在「上查下查」里能看到来源）
            if (($to['type'] ?? '') === 'select_data' && ($to['specialSettings']['__targetFormKey'] ?? '') === $source) {
                continue;
            }
            $status = self::statusStart($to);
            if ($status !== null) {
                $mappings[] = ['target' => $tid, 'source' => ['kind' => 'const', 'value' => $status], 'by' => 'auto'];
                $taken[$tid] = true;

                continue;
            }
            $hit = self::pick($to, $rowCols, $stem, $used) ?? self::pick($to, $srcRoot, $stem, $used);
            if ($hit === null) {
                // 「申请日期」「下达日期」「发现日期」：生成那一刻就是这张单的日期
                if (($to['type'] ?? '') === 'date_time' && preg_match(self::NOW_DATE, (string) ($to['label'] ?? '')) === 1) {
                    $mappings[] = ['target' => $tid, 'source' => ['kind' => 'now'], 'by' => 'auto'];
                    $taken[$tid] = true;

                    continue;
                }
                // 「来源类型」「隐患来源」有一个选项说的就是来源单据（「事故调查」「隐患排查」）：填这个选项
                $origin = self::originOption($to, DocRules::formName($bp, $source));
                if ($origin !== null) {
                    $mappings[] = ['target' => $tid, 'source' => ['kind' => 'const', 'value' => $origin], 'by' => 'auto'];
                    $taken[$tid] = true;
                }

                continue;
            }
            $kind = isset(DocRuleFields::byId($rowCols)[(string) $hit['id']]) ? 'row' : 'root';
            $used[(string) $hit['id']] = true;
            $mappings[] = ['target' => $tid, 'source' => ['kind' => $kind, 'field' => (string) $hit['id']], 'by' => 'auto'];
            $taken[$tid] = true;
        }

        $rule['mappings'] = $mappings;

        // 两边都有同名的明细：整张带过去（按行生成时来源的明细已经拆成一张张了，不再整张带）
        if ($rule['split'] !== 'row') {
            $rule['subforms'] = self::autoSubforms($rule, $src, $dst);
        }

        return $rule;
    }

    /** 「人员」该取来源里的哪个人：负责人 / 发起人这类在前 */
    private const PERSON = ['负责人', '责任人', '申请人', '发起人', '提交人', '填报人', '创建人', '登记人', '经办人', '检查人', '巡检人', '上报人', '报告人'];

    /** 生成那一刻就能定的日期（完成、验收、截止这类要后面的人填，不取当天） */
    private const LATER_DATE = '/(完成|验收|截止|期限|到期|结束|计划|预计|复查|关闭|办结|评估|签订|生效|失效)/u';

    /**
     * 目标里还没有来源的必填项，先试着给一个说得通的值（不改客户要的必填校验）：
     *  - 表单上配了默认值：照默认值填（当天、固定选项 / 文字）；
     *  - 日期：开始、下达、发现这一类取生成时的时间（完成、验收、截止这类不填，留给后面的人）；
     *  - 人员：取来源单据的负责人 / 发起人这类人员项；
     *  - 部门：取来源单据的部门项，没有就取目标里已经填了的人员的主部门；
     *  - 状态：「待…」起始值（autoMap 已经填了）；流水号平台自动编，不用填。
     * 还是填不了的由 DocRules::missing() 列出来，这条规则就先不写进平台。
     *
     * @param  array<string, mixed>  $rule
     * @return array<string, mixed>
     */
    public static function fillRequired(Blueprint $bp, array $rule): array
    {
        $source = (string) $rule['source'];
        $src = DocRuleFields::root($bp->fields($source));
        $dst = DocRuleFields::root($bp->fields((string) $rule['target']));
        $taken = array_flip(array_column($rule['mappings'], 'target'));
        $skip = array_flip($rule['no_carry']);
        $usedPeople = [];
        foreach ($rule['mappings'] as $m) {
            if (($m['source']['kind'] ?? '') === 'root') {
                $usedPeople[(string) $m['source']['field']] = true;
            }
        }
        $later = [];

        foreach ($dst as $to) {
            $tid = (string) $to['id'];
            if (($to['required'] ?? false) !== true || isset($taken[$tid]) || isset($skip[$tid]) || ! DocRuleFields::writable($to) || DocRuleFields::formula($to)) {
                continue;
            }
            $type = (string) ($to['type'] ?? '');
            $label = (string) ($to['label'] ?? '');
            $ss = is_array($to['specialSettings'] ?? null) ? $to['specialSettings'] : [];
            $fill = null;

            if ($type === 'date_time' && (($ss['defaultCurrentTime'] ?? false) === true || preg_match(self::LATER_DATE, $label) !== 1)) {
                $fill = ['kind' => 'now'];
            } elseif (in_array($type, DocRuleFields::CONST_TARGETS, true) && ($default = self::defaultOf($to)) !== null) {
                $fill = ['kind' => 'const', 'value' => $default];
            } elseif (in_array($type, DocRuleFields::MEMBER, true)) {
                $person = self::person($src, $to, $usedPeople);
                if ($person !== null) {
                    $usedPeople[(string) $person['id']] = true;
                    $fill = ['kind' => 'root', 'field' => (string) $person['id']];
                }
            } elseif (in_array($type, ['department_picker', 'department_multi'], true)) {
                $dept = null;
                foreach ($src as $f) {
                    if (DocRuleFields::fits($f, $to)) {
                        $dept = $f;
                        break;
                    }
                }
                if ($dept !== null) {
                    $fill = ['kind' => 'root', 'field' => (string) $dept['id']];
                } else {
                    $later[] = $to; // 等人员项都填上再取主部门
                }
            }
            if ($fill !== null) {
                $rule['mappings'][] = ['target' => $tid, 'source' => $fill, 'by' => 'auto'];
                $taken[$tid] = true;
            }
        }

        // 部门：取目标里已经有来源的人员的主部门（平台 member_dept，生成时才知道是谁）
        if ($later !== []) {
            $byId = DocRuleFields::byId($dst);
            $people = [];
            foreach ($rule['mappings'] as $m) {
                $f = $byId[(string) $m['target']] ?? null;
                if ($f !== null && in_array((string) ($f['type'] ?? ''), DocRuleFields::MEMBER, true)) {
                    $people[] = $f;
                }
            }
            foreach ($later as $to) {
                if ($people === []) {
                    break;
                }
                usort($people, static fn (array $a, array $b): int => self::personRank((string) $a['label']) <=> self::personRank((string) $b['label']));
                $rule['mappings'][] = ['target' => (string) $to['id'], 'source' => ['kind' => 'member_dept', 'of' => (string) $people[0]['id']], 'by' => 'auto'];
            }
        }

        return $rule;
    }

    /** 表单上配的默认值（能当固定值用的） @param array<string, mixed> $f */
    private static function defaultOf(array $f): ?string
    {
        $ss = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
        $raw = $f['defaultValue'] ?? $ss['defaultValue'] ?? null;
        if (($ss['defaultMode'] ?? 'custom') === 'formula' || ! is_scalar($raw) || trim((string) $raw) === '') {
            return null;
        }
        $value = trim((string) $raw);
        $options = DocRuleFields::options($f);
        if (in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true) && ! in_array($value, $options, true)) {
            return null;
        }
        if (in_array((string) ($f['type'] ?? ''), DocRuleFields::NUMERIC, true) && ! is_numeric($value)) {
            return null;
        }

        return $value;
    }

    /**
     * @param  list<array<string, mixed>>  $src
     * @param  array<string, mixed>  $to
     * @param  array<string, true>  $used
     * @return array<string, mixed>|null
     */
    private static function person(array $src, array $to, array $used): ?array
    {
        // 只挑像负责人 / 发起人的（「巡检督导」「验收人」不算）；没带过去的优先，都带过了再复用
        $people = array_values(array_filter($src, static fn (array $f): bool => DocRuleFields::fits($f, $to) && self::personRank((string) ($f['label'] ?? '')) < count(self::PERSON)));
        if ($people === []) {
            return null;
        }
        usort($people, static fn (array $a, array $b): int => [isset($used[(string) $a['id']]) ? 1 : 0, self::personRank((string) $a['label'])]
            <=> [isset($used[(string) $b['id']]) ? 1 : 0, self::personRank((string) $b['label'])]);

        return $people[0];
    }

    /**
     * 自动生成以谁的名义建：来源主表里必填的单选人员项、名字是「××负责人 / ××责任人」的那一项（id）；没有就 null（来源单据的创建人）。
     * 只挑必填的：平台按这一项找人，没填的那张就不生成了。
     */
    public static function actorField(Blueprint $bp, string $source): ?string
    {
        foreach (['负责人', '责任人'] as $word) {
            foreach (DocRuleFields::root($bp->fields($source)) as $f) {
                if (($f['type'] ?? '') === 'member_picker' && ($f['required'] ?? false) === true && str_ends_with((string) ($f['label'] ?? ''), $word)) {
                    return (string) $f['id'];
                }
            }
        }

        return null;
    }

    private static function personRank(string $label): int
    {
        foreach (self::PERSON as $i => $word) {
            if (str_ends_with($label, $word)) {
                return $i;
            }
        }

        return count(self::PERSON);
    }

    /**
     * 目标的这一项在来源里对应哪一项。
     *
     * @param  array<string, mixed>  $to
     * @param  list<array<string, mixed>>  $candidates
     * @param  array<string, true>  $used  已经带过去的来源项（一项来源只给一个目标，名字最像的先拿）
     * @return array<string, mixed>|null
     */
    public static function pick(array $to, array $candidates, string $stem, array $used = []): ?array
    {
        if ($candidates === []) {
            return null;
        }
        $label = (string) ($to['label'] ?? '');
        $code = (string) ($to['code'] ?? '');
        $fits = array_values(array_filter($candidates, static fn (array $f): bool => DocRuleFields::fits($f, $to) && ! in_array((string) ($f['type'] ?? ''), DocRuleFields::NON_DATA, true)));

        $tries = [
            static fn (array $f): bool => DocRules::same((string) ($f['label'] ?? ''), $label),
            static fn (array $f): bool => $code !== '' && (string) ($f['code'] ?? '') === $code && ! preg_match('/^(fld_|field_)?\d+$/', $code),
            // 「巡检备注」← 巡检单「备注」；「整改期限」← 整改单「期限」
            static fn (array $f): bool => mb_strlen($stem) >= 2 && DocRules::same($stem.(string) ($f['label'] ?? ''), $label),
            // 「巡检单号」「来源单号」← 来源的流水号
            static fn (array $f): bool => ($f['type'] ?? '') === 'serial_number' && preg_match(self::SERIAL_REF, $label) === 1
                && (mb_strpos($label, $stem) !== false || preg_match('/^(来源|原|上游|关联)/u', $label) === 1),
        ];

        foreach ($tries as $try) {
            $hits = array_values(array_filter($fits, static fn (array $f): bool => ! isset($used[(string) $f['id']]) && $try($f)));
            if (count($hits) >= 1) {
                return $hits[0];
            }
        }

        return null;
    }

    /** 「来源类型」「隐患来源」「来源渠道」里说的是来源单据的那个选项 @param array<string, mixed> $f */
    public static function originOption(array $f, string $sourceName): ?string
    {
        if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true) || preg_match('/(来源|渠道|出处)(类型|类别)?$/u', (string) ($f['label'] ?? '')) !== 1) {
            return null;
        }
        $stem = DocRuleFields::stem($sourceName);
        foreach (DocRuleFields::options($f) as $o) {
            $core = DocRuleFields::stem($o);
            if (mb_strlen($core) >= 2 && (mb_strpos($sourceName, $core) !== false || mb_strpos($o, $stem) !== false)) {
                return $o;
            }
        }

        return null;
    }

    /** 状态项的起始值：「待整改」「待复查」「待处理」…；不是状态项或没有「待…」选项时 null @param array<string, mixed> $f */
    public static function statusStart(array $f): ?string
    {
        if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true) || preg_match(self::STATUS, (string) ($f['label'] ?? '')) !== 1) {
            return null;
        }
        foreach (DocRuleFields::options($f) as $o) {
            if (preg_match('/^(待|未)/u', $o) === 1) {
                return $o;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $rule
     * @param  list<array<string, mixed>>  $src
     * @param  list<array<string, mixed>>  $dst
     * @return list<array<string, mixed>>
     */
    private static function autoSubforms(array $rule, array $src, array $dst): array
    {
        $kept = array_values(array_filter($rule['subforms'], static fn (array $s): bool => ($s['by'] ?? '') === 'chat'));
        $busy = array_flip(array_column($kept, 'target'));
        $busySrc = array_flip(array_column($kept, 'source'));

        foreach (DocRuleFields::subforms($dst) as $t) {
            if (isset($busy[(string) $t['id']]) || in_array((string) $t['id'], $rule['no_carry'], true)) {
                continue;
            }
            $best = null;
            foreach (DocRuleFields::subforms($src) as $s) {
                if (isset($busySrc[(string) $s['id']])) {
                    continue;
                }
                $columns = [];
                $used = [];
                foreach (DocRuleFields::columnsOf($dst, (string) $t['id']) as $tc) {
                    if (! DocRuleFields::writable($tc) || DocRuleFields::formula($tc)) {
                        continue;
                    }
                    $hit = self::pick($tc, DocRuleFields::columnsOf($src, (string) $s['id']), '', $used);
                    if ($hit !== null) {
                        $used[(string) $hit['id']] = true;
                        $columns[] = ['target' => (string) $tc['id'], 'source' => (string) $hit['id']];
                    }
                }
                // 明细名字对得上，或者至少两列对得上，才算同一张明细
                $named = DocRules::same((string) ($s['label'] ?? ''), (string) ($t['label'] ?? ''));
                if ($columns !== [] && ($named || count($columns) >= 2) && ($best === null || count($columns) > count($best['columns']))) {
                    $best = ['target' => (string) $t['id'], 'source' => (string) $s['id'], 'columns' => $columns, 'by' => 'auto'];
                }
            }
            if ($best !== null) {
                $kept[] = $best;
                $busySrc[$best['source']] = true;
            }
        }

        return array_slice($kept, 0, 5);
    }
}
