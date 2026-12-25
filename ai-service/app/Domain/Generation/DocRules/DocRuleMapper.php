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
        // 复测 F22（HK22 · S2，审批不可绕过）：目标单上当审批人用的人员项一律不自动带值（带了来源的申请人，生成的单子提交即自审自过）
        $skip += \App\Domain\Generation\Followthrough\ApproverFields::ids($bp, $target);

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
            // 复测 F10：人员项按角色对（「返工技师」← 施工技师，不是申请人）
            if ($hit === null && in_array((string) ($to['type'] ?? ''), DocRuleFields::MEMBER, true)) {
                $hit = self::sameRole($srcRoot, $to, $used);
            }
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
        // 复测 F5 · 轻微：客户自己点了要带哪几项（有 chat 映射）就只带那几项，不再自作主张把明细整张带过去
        // （#76 把报修单的「更换配件明细」整张带进保养记录，配件费会重复统计）
        $userListed = array_filter($rule['mappings'], static fn (array $m): bool => ($m['by'] ?? '') === 'chat') !== [];
        if ($rule['split'] !== 'row') {
            $rule['subforms'] = self::autoSubforms($rule, $src, $dst, $userListed);
        }

        return $rule;
    }

    /** 「人员」该取来源里的哪个人：负责人 / 发起人这类在前 */
    private const PERSON = ['负责人', '责任人', '申请人', '发起人', '提交人', '填报人', '创建人', '登记人', '经办人', '检查人', '巡检人', '上报人', '报告人'];

    /** 生成那一刻就能定的日期（完成、验收、截止这类要后面的人填，不取当天） */
    // 复测 F15（HK15 · G-A3 / B-G2）：事情发生 / 约好的日子（事故发生时间、补考预约日期、考试时间）不是生成那一刻，不自动填当天，留给人填
    // 复测 F16（HK16 · G-A5）：扩成通用口径——事件 / 计划类日期（回访、复诊、建议、计划、预计、到期、下次…）一律不自动填；
    // 只有「申请 / 登记 / 填报 / 发现…日期」这种生成那一刻就是它的、或者表单默认就是当前时间的，才填生成时刻
    private const LATER_DATE = '/(完成|验收|截止|期限|到期|结束|计划|预计|复查|关闭|办结|评估|签订|生效|失效|发生|事发|案发|出险|事故|故障|预约|约定|考试|上课|培训|出发|到达|到场|离场|入住|离开|就诊|回访|随访|复诊|复检|复测|复审|复核|建议|下次|下一次|下回|整改|跟进|回复|安排|排期|预定|拟|提醒|有效|保修|保质|质保|过期|续费|续约|交付|交货|发货|送达|开工|竣工|上线|实施|执行|启用|报废|归还|还款|付款|收款|入职|离职|出生|生日|体检|治疗|手术|接种|返回|处理|开始|起始)/u';

    /** 表单默认当前时间也不填的：回访、复诊、建议、计划、预计、到期、下次这类一看就是以后的日子 */
    private const PLANNED_DATE = '/(回访|随访|复诊|复检|复查|复测|复审|建议|计划|预计|到期|下次|下一次|下回|预约|约定|期限|截止|过期|有效)/u';

    /** 生成那一刻就是它的日期（申请 / 登记 / 填报…，或者光叫「日期」「时间」） */
    private const NOW_LIKE = '/^(?:日期|时间|日期时间|单据日期|制单日期|开单日期)$|申请|下达|发现|登记|填报|填写|填单|提交|创建|生成|通知|下发|发起|上报|报告|报修|开单|制单|下单|录入|接收|收到|受理|派单|派发|立项/u';

    /** 复测 F16（HK16 · G-A5）：事件 / 计划类日期（回访日期、建议复诊日期…），不该填生成那一刻 */
    public static function isEventDate(string $label): bool
    {
        return preg_match(self::LATER_DATE, $label) === 1 || preg_match(self::NOW_LIKE, $label) !== 1;
    }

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
        // 复测 F22（HK22 · S2）：审批人员项必填也不补（以前补成来源的申请人 → 审批人就是提交人，提交即通过），留给收到的人选
        $skip += \App\Domain\Generation\Followthrough\ApproverFields::ids($bp, (string) $rule['target']);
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

            // 表单上默认当前时间的也一样：事件 / 计划类日期（「回访日期」默认当天）不填生成时刻，留给收到的人按实际填
            if ($type === 'date_time' && (! self::isEventDate($label) || (($ss['defaultCurrentTime'] ?? false) === true && preg_match(self::PLANNED_DATE, $label) !== 1))) {
                $fill = ['kind' => 'now'];
            } elseif (in_array($type, DocRuleFields::CONST_TARGETS, true) && ($default = self::defaultOf($to)) !== null) {
                $fill = ['kind' => 'const', 'value' => $default];
            } elseif (in_array($type, DocRuleFields::MEMBER, true)) {
                // 复测 F10：先按角色找同一类人（「返工技师」← 施工技师），找不到再取负责人 / 申请人这类
                $person = self::sameRole($src, $to, $usedPeople) ?? self::person($src, $to, $usedPeople);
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
                // 这个部门本来该照审批人（整改责任人）填，他要等收到草稿的人选：部门也留空，不能拿申请人的部门顶上
                if (self::followsApprover($bp, (string) $rule['target'], $to, $people[0])) {
                    continue;
                }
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

    /** 干活的人：同角色有好几个（施工技师、试车技师）时优先他 */
    private const DOER = '/^(施工|维修|作业|执行|主修|责任|承修|操作|实施|整改|处理|经办)/u';

    /**
     * 复测 F10：同一类人。目标「返工技师」「复检质检员」去掉前面的限定，剩下的角色词（技师 / 质检员）在来源里找同角色的人员项；
     * 好几个时，干活的那一个（施工 / 维修 / 作业…）在前，没带过去的在前。
     *
     * @param  list<array<string, mixed>>  $src
     * @param  array<string, mixed>  $to
     * @param  array<string, true>  $used
     * @return array<string, mixed>|null
     */
    public static function sameRole(array $src, array $to, array $used = []): ?array
    {
        $role = self::roleWord((string) ($to['label'] ?? ''));
        if ($role === null) {
            return null;
        }
        $hits = array_values(array_filter($src, static fn (array $f): bool => DocRuleFields::fits($f, $to)
            && in_array((string) ($f['type'] ?? ''), DocRuleFields::MEMBER, true) && str_ends_with((string) ($f['label'] ?? ''), $role)));
        if ($hits === []) {
            return null;
        }
        usort($hits, static fn (array $a, array $b): int => [isset($used[(string) $a['id']]) ? 1 : 0, preg_match(self::DOER, (string) $a['label']) === 1 ? 0 : 1, mb_strlen((string) $a['label'])]
            <=> [isset($used[(string) $b['id']]) ? 1 : 0, preg_match(self::DOER, (string) $b['label']) === 1 ? 0 : 1, mb_strlen((string) $b['label'])]);

        return $hits[0];
    }

    /** 「返工技师」→ 技师；「复检质检员」→ 质检员；「申请人」「负责人」这类通用的不算角色 */
    private static function roleWord(string $label): ?string
    {
        if (preg_match('/(技师|技工|师傅|质检员|检验员|巡检员|安全员|仓管员|保管员|采购员|司机|驾驶员|电工|焊工|班组长|班长|组长|主管|经理|工程师|顾问|专员|医生|护士|教师|老师|销售|客服)$/u', $label, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    /** 两边都是选项时：来源的每个选项目标里都有，才能原样带 */
    public static function optionsCarry(array $from, array $to): bool
    {
        if (! in_array((string) ($to['type'] ?? ''), DocRuleFields::CHOICE, true) || ! in_array((string) ($from['type'] ?? ''), DocRuleFields::CHOICE, true)) {
            return true;
        }
        $a = DocRuleFields::options($from);
        $b = DocRuleFields::options($to);
        if ($a === [] || $b === []) {
            return true;
        }
        $norm = static fn (string $s): string => (string) preg_replace('/\s+/u', '', $s);

        return array_diff(array_map($norm, $a), array_map($norm, $b)) === [];
    }

    /**
     * 复测 F10：同名的选项项、因为两边选项不一样没带过去的，说一句（「维修类型」两边选项不同，没带，生成后手选）。
     *
     * @param  array<string, mixed>  $rule
     * @return list<string>
     */
    public static function optionMismatches(Blueprint $bp, array $rule): array
    {
        $src = DocRuleFields::root($bp->fields((string) $rule['source']));
        $mapped = array_flip(array_map(static fn (array $m): string => (string) ($m['target'] ?? ''), is_array($rule['mappings'] ?? null) ? $rule['mappings'] : []));
        $out = [];
        foreach (DocRuleFields::root($bp->fields((string) $rule['target'])) as $to) {
            if (isset($mapped[(string) $to['id']]) || ! in_array((string) ($to['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                continue;
            }
            foreach ($src as $f) {
                if (DocRules::same((string) ($f['label'] ?? ''), (string) ($to['label'] ?? '')) && in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true) && ! self::optionsCarry($f, $to)) {
                    $only = array_values(array_diff(DocRuleFields::options($f), DocRuleFields::options($to)));
                    $out[] = '「'.$to['label'].'」两边的选项不一样（来源的「'.implode('」「', array_slice($only, 0, 4)).'」这边没有），平台不能按选项对应着带，这一项没带，生成后请手选';
                    break;
                }
            }
        }

        return $out;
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

    /** 说的就是填单的人自己那边：照申请人的部门填没错 */
    private const OWN_DEPT = '/申请|提报|发起|填报|上报|报告|报销|制单|经办|所属|所在|创建|提交|登记/u';

    /** 目标上当审批人用的人员项，是不是比挑出来的这个人更该是「这个部门的人」 @param array<string, mixed> $dept @param array<string, mixed> $picked */
    private static function followsApprover(Blueprint $bp, string $target, array $dept, array $picked): bool
    {
        if (preg_match(self::OWN_DEPT, (string) ($dept['label'] ?? '')) === 1) {
            return false;
        }
        foreach (\App\Domain\Generation\Followthrough\ApproverFields::ids($bp, $target) as $label) {
            if (self::personRank($label) < self::personRank((string) ($picked['label'] ?? ''))) {
                return true;
            }
        }

        return false;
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
        // 复测 F10：两边都是选项、来源的选项又不全在目标里（「小修/保养」对「一般维修」）：平台不能按选项对应着带，带过去就是目标选项里没有的值——不带（describe 里照实说）
        $fits = array_values(array_filter($candidates, static fn (array $f): bool => DocRuleFields::fits($f, $to) && ! in_array((string) ($f['type'] ?? ''), DocRuleFields::NON_DATA, true)
            && self::optionsCarry($f, $to) && ! self::roleClash((string) ($f['label'] ?? ''), (string) ($to['label'] ?? ''))));

        $tries = [
            static fn (array $f): bool => DocRules::same((string) ($f['label'] ?? ''), $label) && self::unitsAgree((string) ($f['label'] ?? ''), $label),
            // 复测 F6：code 一样不够（「样本量」和「留样量（g）」都叫 sample_qty）：名字的主体也得对得上
            static fn (array $f): bool => $code !== '' && (string) ($f['code'] ?? '') === $code && ! preg_match('/^(fld_|field_)?\d+$/', $code)
                && self::labelsAgree((string) ($f['label'] ?? ''), $label),
            // 「巡检备注」← 巡检单「备注」；「整改期限」← 整改单「期限」
            static fn (array $f): bool => mb_strlen($stem) >= 2 && DocRules::same($stem.(string) ($f['label'] ?? ''), $label),
            // 「巡检单号」「来源单号」← 来源的流水号
            // 复测 F14（HK14 · N3）：「原报修单号」点了别的单据（报修），来源是验收单时不拿验收单自己的编号去填
            static fn (array $f): bool => ($f['type'] ?? '') === 'serial_number' && preg_match(self::SERIAL_REF, $label) === 1
                && (mb_strpos($label, $stem) !== false || (preg_match('/^(来源|原|上游|关联)/u', $label) === 1 && self::refersToSource($label, $stem))),
        ];

        foreach ($tries as $try) {
            $hits = array_values(array_filter($fits, static fn (array $f): bool => ! isset($used[(string) $f['id']]) && $try($f)));
            if (count($hits) >= 1) {
                return $hits[0];
            }
        }

        return null;
    }

    /**
     * 复测 F14（HK14 · N3）：「原 / 来源 / 关联 ××单号」里的 ×× 是不是来源单据。没点名（「来源单号」「原单号」）算是。
     */
    public static function refersToSource(string $label, string $stem): bool
    {
        $core = (string) preg_replace('/^(来源|原|上游|关联)|(单号|编号|单据号)$/u', '', $label);
        $core = (string) preg_replace('/(单|单据|表)$/u', '', $core);

        return mb_strlen($core) < 2 || mb_strpos($stem, $core) !== false || mb_strpos($core, $stem) !== false;
    }

    /**
     * 复测 F14（HK14 · N3）：两项一个是编号 / 单号、一个是名称 / 名字，说的不是同一样东西（「设备编号」不能取「设备名称」）。
     */
    public static function roleClash(string $from, string $to): bool
    {
        $role = static function (string $s): ?string {
            $s = trim((string) preg_replace('/[（(][^（）()]*[）)]\s*$/u', '', $s));

            return match (true) {
                preg_match('/(编号|单号|编码|代码|代号|号码|序号|批号|型号|工号|ID|No\.?)$/iu', $s) === 1 => 'id',
                preg_match('/(名称|名字|姓名|品名|全称|简称)$/u', $s) === 1 => 'name',
                default => null,
            };
        };
        [$a, $b] = [$role($from), $role($to)];

        return $a !== null && $b !== null && $a !== $b;
    }

    /** 括号里的单位：两边都写了就得一样（「留样量（g）」不收「样本量（件）」） */
    public static function unitsAgree(string $a, string $b): bool
    {
        $unit = static fn (string $s): string => preg_match('/[（(]([^（）()]{1,8})[）)]\s*$/u', $s, $m) === 1 ? mb_strtolower(trim($m[1])) : '';
        [$ua, $ub] = [$unit($a), $unit($b)];

        return $ua === '' || $ub === '' || $ua === $ub;
    }

    /** 名字主体（去掉括号单位）一样或一个包含另一个，且单位不冲突；目标带单位、来源主体又不一样的不算 */
    public static function labelsAgree(string $a, string $b): bool
    {
        $core = static fn (string $s): string => trim((string) preg_replace('/[（(][^（）()]*[）)]/u', '', $s));
        [$ca, $cb] = [$core($a), $core($b)];
        if ($ca === '' || $cb === '' || ! self::unitsAgree($a, $b)) {
            return false;
        }

        return $ca === $cb || (mb_strlen($ca) >= 2 && mb_strlen($cb) >= 2 && (str_contains($ca, $cb) || str_contains($cb, $ca)));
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
    private static function autoSubforms(array $rule, array $src, array $dst, bool $userListed = false): array
    {
        $kept = array_values(array_filter($rule['subforms'], static fn (array $s): bool => ($s['by'] ?? '') === 'chat'));
        if ($userListed) {
            return $kept;
        }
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
                // 明细名字对得上才算同一张明细（复测 F5：只靠「两列对得上」会把「更换配件明细」当成「更换易损件明细」）
                $named = DocRules::same((string) ($s['label'] ?? ''), (string) ($t['label'] ?? ''));
                if ($columns !== [] && $named && ($best === null || count($columns) > count($best['columns']))) {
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
