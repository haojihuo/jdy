<?php

namespace App\Domain\Generation\DocRules;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Support\Text;

/**
 * 复测 F18（HK18 · S-B1，原则 P2）：生成规则的条件小句。
 *
 * 客户的句子里有「…的，」「…时」「如果… / 要是…」这类条件小句（「配送签收时客户说花蔫了的，后面就补一张补送单」），
 * 最终规则的条件却是空的——勾哪张来源单都能生成，和客户说的不一样。原则 P2：这种规则**不建**（已建的撤掉），
 * 照实告诉客户「条件没认准，先没配」，并问清条件；来源单上有近似的选项时指出来，问是不是它。
 *
 * 认法：
 *  - phrase：生成动作前面那一段里，最后一个像条件的小句（有「如果 / 要是 / 一旦…」，或以「的」收尾，或「说 / 选 / 有 / 出现…时」）。
 *    只说时机的（「提交后」「审批通过的」「做完的」「完成后」）不算条件——平台的触发时机本身就是它。
 *  - map：口语条件对到来源主表的单选项（「客户说花蔫了」→ 某个单选项里有「花蔫」这个选项；「评价选差评的」→ 服务评价 = 差评）；
 *    只认恰好一个选项对得上的。手填文字项平台的生成条件判断不了里面写的字，不拿来凑。
 *  - near：对不上时，来源上意思接近的选项（「配送状态」里的「配送异常」），回复里问客户是不是它。
 * 纯规则、不调模型。
 */
final class RuleCondition
{
    /** 条件标记词 */
    private const IF = '/如果|要是|若是|假如|万一|一旦|凡是|但凡|只要|碰到|遇到|遇上|^若/u';

    /** 只说时机、不是条件（平台的触发时机就是它）：「提交后」「审批通过的」「做完了的」 */
    // 复测 F21（HK21 · G-2）：「批下来 / 审批下来 / 批好 / 批复」也是时机（审批通过），不是条件
    private const TIMING = '/(?:审批下来|审下来|批下来|批下了|批好|批复|提交|填完|填好|做完|办完|弄完|完成|结束|完工|审完|批完|审批完|通过|批准|批了|同意|关闭|结案|归档|确认|签收|存完|存好|保存|录完|录好|写完|填写完|登记完|登记好)(?:了)?(?:的|后|之后|以后|时|的时候)?$/u';

    /** 「…时」前面要有状态 / 判断才算条件（「出车时」不算，「客户说不满意时」算） */
    private const STATE = '/说|选|是|为|出现|发现|不|没|未|超|差|坏|蔫|烂|破|损|异常|问题|投诉|错|漏|少于|多于|低于|高于|大于|小于/u';

    /** 引出条件内容的词：「客户说花蔫了」→「花蔫了」 */
    private const SAY = '/^.*(?:说|反馈|反映|觉得|嫌|投诉|选了|选的是|选成|选|勾了|勾选|填了|填的是|是|为|出现了?|发现了?|有)/u';

    /** 复测 F20（HK20 · S-3）：几个值连着说（「中评或差评」「中评、差评」「拒收和让步接收」） */
    private const ANY_OF = '/或者|或是|抑或|或(?!许)|、|以及|和|及(?![时格早])|\/|加上|还是|跟|同(?![意时步事样])|与/u';

    /** 复测 F21（HK21 · S3）：「跟 / 同 / 与」也常在表名、项名里（「取衣与服务评价」），只有前后真的是两个以上选项值时才当并列 */
    private const WEAK = '/跟|同(?![意时步事样])|与/u';

    /** 复测 F21（HK21 · S4）：生成动作前的时间副词（「…差评的赶紧生成」），不是条件的一部分 */
    // 复测 F22（HK22 · S6）：速速 / 火速 / 务必 / 必须 / 需要 / 一定要 / 给我
    // 复测 F23（HK23 · H23-S3）：麻烦（您）/ 劳烦 / 劳驾 也不是条件的一部分（「差评的麻烦立刻生成」）
    private const SOON = '麻烦您|麻烦你|麻烦|劳烦|劳驾|就|则|那就|便|那么|回头|后面|随后|然后|马上|立马|立刻|立即|随即|当即|即刻|赶紧|赶快|抓紧|尽快|第一时间|当场|及时|速速|火速|务必要|务必|必须要|必须|一定要|需要|需|一律|都|也|要|就要|得|自动|直接|提前|顺手|给我|帮我|帮忙给|帮忙|帮着|给|帮|再';

    /** 问题类说法（对不上时用来找近似选项） */
    private const PROBLEM = '/不合格|不良|异常|问题|坏|损|破|蔫|烂|错|漏|投诉|不满意|差评|退|拒|超标|超期|过期|延误|迟/u';

    /**
     * 生成规则那句话里的条件小句（去掉「如果」「的」这类壳）；没有条件、或者只是时机，返回 null。
     */
    public static function phrase(string $said): ?string
    {
        $head = self::head($said);
        // 复测 F24（HK24 · H24-S6）：「除了好评，其余服务评价都要出返洗单」「好评以外的服务评价，都给开一张」= 不是好评（主语在后）
        if (preg_match('/(?:除了|除去|除开|除)「?([^，,。；;「」除]{1,12}?)」?(?:以外|之外|外)?(?:的)?[，,]?\s*(?:其余|其他|其它|别的|剩下|剩余|另外)/u', $head, $em) === 1
            || preg_match('/(?:^|[，,；;。])\s*「?([^，,。；;「」除]{1,12}?)」?(?:以外|之外)的/u', $head, $em) === 1
            || preg_match('/(?:除了|除去|除开|除)「?([^，,。；;「」除]{1,12}?)」?(?:以外|之外|外)[，,]?\s*(?:都|全|一律|统统)/u', $said, $em) === 1) {
            return '不是'.trim($em[1]);
        }
        $clauses = array_values(array_filter(array_map('trim', preg_split('/[，,]+/u', $head) ?: []), static fn (string $c): bool => $c !== ''));
        for ($i = count($clauses) - 1; $i >= 0; $i--) {
            // 复测 F20（HK20 · S-4）：「…的话立马 / 立刻 / 随即 / 当即生成…」
            // 复测 F21（HK21 · S4）：「赶紧 / 赶快 / 抓紧 / 第一时间 / 当场…」也是时间副词，可以叠着说（「的话就马上」）
            $c = trim($clauses[$i]);
            for ($k = 0; $k < 3; $k++) {
                $c = trim((string) preg_replace('/(?:'.self::SOON.')$/u', '', $c));
            }
            if ($c === '') {
                continue;
            }
            $cond = null;
            if (preg_match(self::IF, $c) === 1) {
                $cond = (string) preg_replace('/^.*?(?:如果|要是|若是|假如|万一|一旦|凡是|但凡|只要|碰到|遇到|遇上|若)/u', '', $c);
            } elseif (preg_match('/的$/u', $c) === 1) {
                $cond = $c;
            } elseif (preg_match('/的话$/u', $c) === 1) {
                // 复测 F19（HK19 · S-A3）：「种植体松动了的话就生成返修单」
                $cond = (string) preg_replace('/的话$/u', '', $c);
            } elseif (preg_match('/(?:时|的时候)$/u', $c) === 1 && preg_match(self::STATE, $c) === 1) {
                $cond = $c;
            } elseif ((preg_match('/(?:就|则|便|都|立马|马上|立刻|立即|随即|当即|即刻|赶紧|赶快|抓紧|尽快|第一时间|当场|及时|速速|火速|务必|必须|需要)$/u', $clauses[$i]) === 1
                    // 复测 F20（HK20 · S-4）：「复诊时种植体松动了，立马生成返修单」——后一小句只剩「立马 / 马上…」
                    || ($i + 1 < count($clauses) && preg_match('/^(?:就|则|便|都|一律|立马|马上|立刻|立即|随即|当即|即刻|赶紧|赶快|抓紧|尽快|第一时间|当场|及时|速速|火速|务必|必须|需要)$/u', $clauses[$i + 1]) === 1))
                && (preg_match('/了$/u', $c) === 1 || preg_match(self::STATE, $c) === 1)) {
                // 复测 F19（HK19 · S-A3）：「复诊时种植体松动了就建返修单」「复诊发现种植体松动则出返修单」——没有「的」，就 / 则 / 便 前面那段是条件
                $cond = (string) preg_replace('/了$/u', '', $c);
            }
            if ($cond === null) {
                continue;
            }
            $cond = trim((string) preg_replace('/(?:的时候|时|的)$/u', '', trim($cond)));
            if ($cond === '' || mb_strlen($cond) < 2) {
                continue;
            }
            if (preg_match(self::TIMING, $cond) === 1 && preg_match(self::STATE, (string) preg_replace(self::TIMING, '', $cond)) !== 1) {
                return null;
            }

            return $cond;
        }

        return null;
    }

    /** 条件里真正要判断的那几个字（「配送签收时客户说花蔫了」→「花蔫」） */
    public static function core(string $phrase): string
    {
        $phrase = self::norm($phrase);
        $last = (string) preg_replace('/^.*(?:时|的时候)/u', '', $phrase);
        $core = (string) preg_replace(self::SAY, '', $last !== '' ? $last : $phrase);
        if (mb_strlen($core) < 2) {
            $core = $last !== '' ? $last : $phrase;
        }

        return trim((string) preg_replace('/(?:了|的|啦|呢|吗)+$/u', '', Text::trim($core, " 「」\"'")));
    }

    /**
     * 口语条件对到来源主表的单选项：恰好一个选项对得上才认。
     *
     * @return array{field: string, op: string, value: string}|null
     */
    public static function map(Blueprint $bp, string $source, string $phrase): ?array
    {
        $core = self::core($phrase);
        if (mb_strlen($core) < 2) {
            return null;
        }
        // 复测 F20（HK20 · S-3，原则 P2）：「中评或差评」说了几个值——只能整体配上（mapAll），绝不只配其中一个
        // 复测 F21（HK21 · S3）：不管用什么连接词（跟 / 要么…要么 / 还是…），话里出现两个以上选项值就不是一个值
        if (self::several($bp, $source, $core)) {
            return null;
        }
        $hits = [];
        foreach (DocRuleFields::root($bp->fields($source)) as $f) {
            if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                continue;
            }
            foreach (DocRuleFields::options($f) as $o) {
                $o = trim((string) $o);
                $stem = (string) preg_replace('/^(?:已|有|是)/u', '', $o);
                if (mb_strlen($stem) < 2) {
                    continue;
                }
                // 「不满意」里有「满意」：选项被条件包含时，条件里紧挨着它前面不能是「不 / 没 / 未」
                $inCore = mb_strpos($core, $stem);
                // 复测 F19（HK19）：「不是好评」「没选合格」「不为合格」——否定词和选项之间隔着 是 / 为 / 选 / 给 / 打 也算否定
                $ok = ($inCore !== false && ! preg_match('/[不没未非别](?:是|为|选|选了|给|给了|打|打了|属于|算)?$/u', mb_substr($core, 0, $inCore)))
                    || ($inCore === false && mb_strlen($core) >= 2 && str_contains($o, $core));
                // 复测 F19（HK19 · S-A2，原则 P2）：只有字面上沾边不算——「赶上取衣等待久的」里有「取衣」，可选项是「已取衣」，
                // 说的是等太久、不是取了衣。选项对上的那几个字拿掉后，剩下的还在说别的事（「等待久」），就不认
                if ($ok && $inCore !== false && self::leftover($core, $stem) !== '') {
                    $ok = false;
                }
                // 「取衣评价不是好评」：core() 把「…不是」整段去掉只剩「好评」，否定要回原话里看
                if ($ok && preg_match('/[不没未非别](?:是|为|选|选了|选的是|给|给了|打|打了|属于|算|填|填了)?「?'.preg_quote($stem, '/').'/u', $phrase) === 1) {
                    $ok = false;
                }
                if ($ok) {
                    $hits[(string) $f['id'].'|'.$o] = ['field' => (string) $f['id'], 'op' => 'eq', 'value' => $o, 'len' => mb_strlen($stem)];
                }
            }
        }
        // 复测 F19（HK19 · S-A3）：是 / 否 这类项按项名认（「种植体松动了」→ 「种植体松动」= 是）；说的是没有 / 不 的不认
        if ($hits === []) {
            foreach (DocRuleFields::root($bp->fields($source)) as $f) {
                if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                    continue;
                }
                $label = trim((string) preg_replace('/[（(][^）)]*[）)]/u', '', (string) ($f['label'] ?? '')));
                $label = (string) preg_replace('/^(?:是否|有无|有没有)/u', '', $label);
                $opts = array_map(static fn ($o): string => trim((string) $o), DocRuleFields::options($f));
                $yes = in_array('是', $opts, true) ? '是' : (in_array('有', $opts, true) ? '有' : null);
                $at = mb_strlen($label) >= 2 ? mb_strpos($core, $label) : false;
                if ($yes === null || $at === false || preg_match('/[不没未无非]$/u', mb_substr($core, 0, $at)) === 1 || preg_match('/^[不没未无]/u', mb_substr($core, $at + mb_strlen($label))) === 1) {
                    continue;
                }
                if (self::leftover($core, $label) === '') {
                    $hits[(string) $f['id'].'|'.$yes] = ['field' => (string) $f['id'], 'op' => 'eq', 'value' => $yes, 'len' => mb_strlen($label)];
                }
            }
        }
        if ($hits === []) {
            return null;
        }
        $hits = array_values($hits);
        usort($hits, static fn (array $a, array $b): int => $b['len'] <=> $a['len']);
        $top = array_values(array_filter($hits, static fn (array $h): bool => $h['len'] === $hits[0]['len']));
        if (count($top) !== 1) {
            return null;
        }

        return ['field' => $top[0]['field'], 'op' => 'eq', 'value' => $top[0]['value']];
    }

    /**
     * 复测 F20（HK20 · S-3）：口语条件对到来源单上的条件，可以是几个值（「中评或差评」→ 服务评价是中评或差评，
     * 按平台能执行的「填了 + 不是其余选项」写出来）。几个值必须全对上同一个单选项，配不全返回 null（不建，照 P2 说清楚）。
     *
     * @return list<array{field: string, op: string, value: string}>|null
     */
    public static function mapAll(Blueprint $bp, string $source, string $phrase): ?array
    {
        $core = self::core($phrase);
        if (! self::several($bp, $source, $core)) {
            $one = self::map($bp, $source, $phrase);
            // 复测 F23（HK23 · B-S2）：「不是好评 / 除了好评 / 非好评」= 来源选项里除好评以外的全部值，整体配上（绝不只配其中一个）
            if ($one === null && ($neg = self::complement($bp, $source, $phrase)) !== []) {
                $f = DocRuleFields::byId(DocRuleFields::root($bp->fields($source)))[$neg[0]['field']] ?? null;

                return $f === null ? null : DocRuleConditions::anyOf(array_map(static fn (array $v): array => ['field' => $v['field'], 'op' => 'eq', 'value' => $v['value']], $neg), [$neg[0]['field'] => $f])[0];
            }

            return $one === null ? null : [$one];
        }
        $parts = array_values(array_filter(array_map('trim', preg_split(self::ANY_OF, $core) ?: []), static fn (string $p): bool => $p !== ''));
        if (count($parts) < 2) {
            return self::byValues($bp, $source, $core);
        }
        $found = [];
        foreach (DocRuleFields::root($bp->fields($source)) as $f) {
            if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                continue;
            }
            $opts = array_map(static fn ($o): string => trim((string) $o), DocRuleFields::options($f));
            $vals = [];
            foreach ($parts as $i => $p) {
                $hit = null;
                $best = 0;
                foreach ($opts as $o) {
                    foreach (array_unique([$o, (string) preg_replace('/^(?:已|有|是)/u', '', $o)]) as $w) {
                        if (mb_strlen($w) < 2 || mb_strlen($w) <= $best) {
                            continue;
                        }
                        // 第一段：选项在最后（「顾客给了中评」），前面不能是否定；后面几段：选项打头、后面没别的意思（「差评」「差评的」）
                        $ok = $i === 0
                            ? (mb_substr($p, -mb_strlen($w)) === $w && preg_match('/[不没未非别](?:是|为|选|选了|给|给了|打|打了|属于|算)?$/u', mb_substr($p, 0, mb_strlen($p) - mb_strlen($w))) !== 1)
                            : (str_starts_with($p, $w) && self::leftover($p, $w) === '');
                        if ($ok) {
                            [$hit, $best] = [$o, mb_strlen($w)];
                        }
                    }
                }
                if ($hit === null) {
                    $vals = null;
                    break;
                }
                $vals[] = $hit;
            }
            if ($vals !== null && count(array_unique($vals)) === count($parts)) {
                $found[] = [$f, array_values(array_unique($vals))];
            }
        }
        if (count($found) !== 1) {
            // 复测 F21（HK21 · S3）：按连接词拆不开（「服务评价打了中评跟差评」前半段带着项名），按话里出现的选项值整体配
            return self::byValues($bp, $source, $core);
        }
        [$f, $vals] = $found[0];
        foreach ($vals as $v) {
            if (preg_match('/[不没未非别](?:是|为|选|选了|选的是|给|给了|打|打了|属于|算|填|填了)?「?'.preg_quote($v, '/').'/u', $phrase) === 1) {
                return null;
            }
        }
        $conds = DocRuleConditions::anyOf(array_map(static fn (string $v): array => ['field' => (string) $f['id'], 'op' => 'eq', 'value' => $v], $vals), [(string) $f['id'] => $f])[0];
        // 平台写不出「其中之一」（只剩一个 eq）就是只配了一部分：不要
        $eqs = array_filter($conds, static fn (array $c): bool => $c['op'] === 'eq');

        return $eqs !== [] ? null : $conds;
    }

    /**
     * 复测 F20（HK20 · S-3）：客户说了几个值（「中评或差评」），已配的条件只盖住了其中一部分（只有「= 差评」）。
     * 返回没盖住的那几段；不是几个值的说法、或者都盖住了，返回 null。
     *
     * @return list<string>|null
     */
    public static function uncovered(Blueprint $bp, array $rule, string $said): ?array
    {
        $phrase = self::phrase($said);
        $conds = array_values(array_filter((array) ($rule['conditions'] ?? []), 'is_array'));
        if ($conds === []) {
            return null;
        }
        // 复测 F21（HK21 · S3 总兜底）：条件小句里出现的来源选项值，每一个都要被已配的条件盖住
        $gap = self::notCovered($bp, $rule, self::valuesIn($bp, (string) ($rule['source'] ?? ''), self::condText($said)));
        // 复测 F23（HK23 · B-S2）：「只要不是好评」= 除好评以外的全部值（中评、差评）都要盖住；只配了差评 = 只盖住一部分
        $neg = self::complement($bp, (string) ($rule['source'] ?? ''), self::condText($said));
        if ($neg !== []) {
            $gap = array_values(array_unique([...$gap, ...self::notCovered($bp, $rule, $neg)]));
        }
        if ($phrase === null) {
            return $gap === [] ? null : $gap;
        }
        $core = self::core($phrase);
        if (preg_match(self::ANY_OF, $core) !== 1) {
            return $gap === [] ? null : $gap;
        }
        $fields = DocRuleFields::byId(DocRuleFields::root($bp->fields((string) ($rule['source'] ?? ''))));
        $covered = [];
        $by = [];
        foreach ($conds as $c) {
            $by[(string) ($c['field'] ?? '')][] = ['op' => (string) ($c['op'] ?? ''), 'value' => trim((string) ($c['value'] ?? ''))];
            if (($c['op'] ?? '') === 'eq') {
                $covered[] = trim((string) ($c['value'] ?? ''));
            }
        }
        foreach ($by as $field => $cs) {
            $covered = [...$covered, ...(DocRuleConditions::asAnyOf($cs, $fields[$field] ?? null) ?? [])];
        }
        $missing = [];
        foreach (preg_split(self::ANY_OF, $core) ?: [] as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            $hit = false;
            foreach ($covered as $v) {
                $stem = (string) preg_replace('/^(?:已|有|是)/u', '', $v);
                $hit = $hit || (mb_strlen($stem) >= 2 && str_contains($p, $stem));
            }
            if (! $hit) {
                $missing[] = $p;
            }
        }
        // 以话里出现的选项值为准；按连接词拆出的原话片段已经把漏掉的值都包住时，仍报原话片段（复测 F20 口径：「顾客给了中评」）；
        // 拆的是表名里的「与」时不算
        if ($gap !== []) {
            $inSegments = $missing !== [] && array_filter($gap, static fn (string $v): bool => array_filter($missing, static fn (string $p): bool => str_contains($p, $v)) === []) === [];

            return $inSegments ? $missing : $gap;
        }
        if ($gap === [] && $missing !== [] && preg_match(self::ANY_OF, (string) preg_replace(self::WEAK, '', $core)) !== 1) {
            $missing = [];
        }

        return $missing === [] ? null : $missing;
    }

    /**
     * 复测 F19：条件里对上的那几个字后面还剩下的实义词（去掉「问题 / 方面 / 了」这类壳）。
     * 空 = 说的就是这个选项；不空 = 还在说别的（「等待久」），不能当它。
     */
    public static function leftover(string $core, string $hit): string
    {
        // 只看对上的那几个字后面还说了什么：前面是主语 / 时机（「印完质检不合格」的「印完质检」），后面是在说它怎么了（「取衣等待久」的「等待久」）
        $at = mb_strpos($core, $hit);
        // 复测 F20（HK20 · S-3）：「中评或差评」里的「差评」——前面紧挨着「或 / 、 / 和」，说的是几个值里的一个，不是全部
        if ($at !== false && $at > 0 && preg_match('/(?:或者|或是|或|、|以及|和|及|\/)$/u', mb_substr($core, 0, $at)) === 1) {
            return mb_substr($core, 0, $at);
        }
        $rest = $at === false ? $core : mb_substr($core, $at + mb_strlen($hit));
        $rest = (string) preg_replace('/赶上|碰上|碰到|遇到|遇上|要是|如果|只要|一旦|但凡|凡是|客户|顾客|患者|病人|用户|医生|评估|检查|发现|反馈|反映|觉得|认为|说|选了?|勾了?|填了?|属于|类型|类别|方面|情况|这种|那种|这类|那类|问题|的|了|是|为|有|就|时|呢|啦|吧|都|也|里|中|上/u', '', $rest);

        return trim((string) preg_replace('/[\s，,。、「」]/u', '', $rest));
    }

    /**
     * 复测 F19（HK19 · S-A2）：已经配上的条件只是字面沾边（「取衣状态 = 已取衣」对「赶上取衣等待久」）——
     * 条件值去掉「已 / 有 / 是」的那几个字在客户的条件里，但拿掉后还剩别的实义词。
     */
    public static function literalOnly(Blueprint $bp, array $rule, string $said): bool
    {
        $phrase = self::phrase($said);
        $conds = (array) ($rule['conditions'] ?? []);
        if ($phrase === null || $conds === [] || self::mapAll($bp, (string) ($rule['source'] ?? ''), $phrase) !== null) {
            return false;
        }
        $core = self::core($phrase);
        // 复测 F20（HK20 · S-3）：几个值的说法只配了一部分，由 uncovered 说，不算字面沾边
        if (self::several($bp, (string) ($rule['source'] ?? ''), $core)) {
            return false;
        }
        foreach ($conds as $c) {
            $v = trim((string) (is_array($c) ? ($c['value'] ?? '') : ''));
            $stem = (string) preg_replace('/^(?:已|有|是)/u', '', $v);
            if (mb_strlen($stem) >= 2 && str_contains($core, $stem) && self::leftover($core, $stem) !== '') {
                return true;
            }
        }

        return false;
    }

    /** 已配上的条件（「字段 = 值」）说给人听 */
    public static function shown(Blueprint $bp, array $rule): string
    {
        $fields = DocRuleFields::byId(DocRuleFields::root($bp->fields((string) ($rule['source'] ?? ''))));
        $parts = [];
        foreach ((array) ($rule['conditions'] ?? []) as $c) {
            if (is_array($c)) {
                $parts[] = (string) ($fields[(string) ($c['field'] ?? '')]['label'] ?? $c['field'] ?? '').' = '.(string) ($c['value'] ?? '');
            }
        }

        return implode('、', $parts);
    }

    /**
     * 对不上时，来源上意思接近的那几个选项：「「配送状态」里的「配送异常」」。最多 3 个。
     *
     * @return list<string>
     */
    public static function near(Blueprint $bp, string $source, string $phrase): array
    {
        $core = self::core($phrase);
        $problem = preg_match(self::PROBLEM, $core.$phrase) === 1;
        // 复测 F19（HK19 · S-A2）：近似项按「连着对上几个字」排，不按沾一个字；复选框里的选项（「评价标签」）也拿来当近似项给客户挑
        $scored = [];
        foreach (DocRuleFields::root($bp->fields($source)) as $f) {
            $type = (string) ($f['type'] ?? '');
            if (! in_array($type, DocRuleFields::CHOICE, true) && $type !== 'checkbox') {
                continue;
            }
            foreach (DocRuleFields::options($f) as $o) {
                $o = trim((string) $o);
                $run = self::commonRun($core, $o);
                $shares = false;
                foreach (mb_str_split($core) as $ch) {
                    $shares = $shares || (preg_match('/[\x{4e00}-\x{9fa5}]/u', $ch) === 1 && ! str_contains('的了是有说客户人单', $ch) && str_contains($o, $ch));
                }
                if (($problem && preg_match(self::PROBLEM, $o) === 1) || $shares) {
                    $scored[] = [$run, '「'.(string) ($f['label'] ?? '').'」里'.($type === 'checkbox' ? '勾了' : '的').'「'.$o.'」', $run];
                }
            }
        }
        usort($scored, static fn (array $a, array $b): int => $b[0] <=> $a[0]);
        // 有连着对上 3 个字以上的，就只给这些（「取衣等待久」→「评价标签」里的「取衣等待久」），不再列只沾了「取衣」两个字的
        $best = $scored[0][2] ?? 0;
        if ($best >= 3) {
            $scored = array_values(array_filter($scored, static fn (array $x): bool => $x[2] >= 3));
        }

        return array_slice(array_values(array_unique(array_map(static fn (array $x): string => $x[1], $scored))), 0, 3);
    }

    /** 两段话里连着相同的最长几个字 */
    private static function commonRun(string $a, string $b): int
    {
        $x = mb_str_split($a);
        $best = 0;
        for ($i = 0; $i < count($x); $i++) {
            for ($len = count($x) - $i; $len > $best; $len--) {
                if (str_contains($b, implode('', array_slice($x, $i, $len)))) {
                    $best = $len;
                    break;
                }
            }
        }

        return $best;
    }

    /**
     * 原则 P2：这条规则（客户那句话 + 最终规则）缺了条件——话里有条件小句，规则的条件却是空的。
     */
    public static function lacking(array $rule, string $said, ?Blueprint $bp = null): bool
    {
        if (((array) ($rule['conditions'] ?? [])) !== []) {
            return false;
        }
        // 复测 F21（HK21 · S4 总兜底，P2 加强）：条件小句认不出，但话里有来源单的选项值（「服务评价差评的赶紧生成」）——规则不能没条件
        // 复测 F24（HK24 · H24-S6）：否定说到的值（「除了好评」「好评以外」）也算话里有条件
        return self::phrase($said) !== null
            || ($bp !== null && self::valuesIn($bp, (string) ($rule['source'] ?? ''), self::condText($said), true) !== []);
    }

    /** 话里有条件小句、来源单上对不出来（这条规则不能建） */
    public static function unmappable(Blueprint $bp, string $source, string $said): bool
    {
        $phrase = self::phrase($said);

        return $phrase !== null && self::mapAll($bp, $source, $phrase) === null && self::viaFlag($bp, $source, $said) === null;
    }

    /** 给客户看的那一句：条件没认准、先没配，问清条件 */
    public static function line(Blueprint $bp, string $source, string $target, string $said, bool $removed = false): string
    {
        $phrase = (string) self::phrase($said);
        $src = DocRules::formName($bp, $source);
        $dst = DocRules::formName($bp, $target);
        $near = self::near($bp, $source, $phrase);
        // 复测 F21（HK21 · G-1）：说的那一项在明细（子表）里——理由照实说（不是「手填文字」），表头上能当条件的「是否…」项给出来
        $detail = self::detailHit($bp, $source, $phrase !== '' ? $phrase : self::condText($said));
        $how = $detail !== null
            ? '「'.$detail['label'].'」在'.$src.'的明细（子表）里，一张单有好几行，平台的生成条件只能用表头的项'
                .(($flag = self::flagFor($bp, $source, $detail)) !== null ? '；表头的「'.$flag['label'].'」是按它算出来的，可以用「'.$flag['label'].' = 是」当条件' : '').'。'
            : ($near !== []
                ? $src.'上没有正好对得上的选项；'.implode('、', $near).'意思接近，是不是指这个？'
                : $src.'上没有能表达它的选项（手填文字的项平台的生成条件判断不了里面写的字）。');
        $addHint = $near === [] && $detail === null;

        $phrase = $phrase !== '' ? $phrase : self::condText($said);

        return '「'.mb_substr(trim($said), 0, 40).'」：生成条件「'.$phrase.'」我没认准（'.$how.'），'
            .($removed ? '已经把这条没条件的规则撤掉了' : '这条规则先没配').'，免得每张'.$src.'都能生成'.$dst.'。'
            .'请跟我说清楚条件，比如「'.$src.'的X选Y的，自动生成'.$dst.'」'.($addHint ? '，或者先在'.$src.'上加一个单选项来记这种情况' : '').'，我来配。';
    }

    /** 复测 F21（HK21 · S3）：「要么 A 要么 B」「A 还是 B」「A 抑或 B」统一成「A 或 B」 */
    private static function norm(string $phrase): string
    {
        $phrase = (string) preg_replace('/要么\s*([^，,；;。]+?)\s*要么/u', '$1或', $phrase);

        return str_replace(['还是', '抑或', '或是'], '或', $phrase);
    }

    /** 说的是几个值（「中评或差评」「中评跟差评」「要么中评要么差评」）：有并列连接词，或者话里出现了两个以上选项值 */
    private static function several(Blueprint $bp, string $source, string $core): bool
    {
        $strong = (string) preg_replace(self::WEAK, '', $core);
        if (preg_match(self::ANY_OF, $strong) === 1) {
            return true;
        }

        return count(self::valuesIn($bp, $source, $core, true)) >= 2;
    }

    /**
     * 复测 F21（HK21 · S3 / S4 总兜底）：一段话里出现的来源主表单选项的选项值（不算前面带否定的、不算「审批通过后」这类时机）。
     * 长的先认、认过的字不再给短的用（「部分取衣」里的「取衣」不算「已取衣」）。$withNegated = true 时否定的也算（判断「说了几个值」用）。
     *
     * @return list<array{field: string, value: string}>
     */
    public static function valuesIn(Blueprint $bp, string $source, string $text, bool $withNegated = false): array
    {
        $text = trim($text);
        if ($text === '' || $source === '') {
            return [];
        }
        $opts = [];
        foreach (DocRuleFields::root($bp->fields($source)) as $f) {
            if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                continue;
            }
            foreach (DocRuleFields::options($f) as $o) {
                $o = trim((string) $o);
                if (mb_strlen($o) >= 2) {
                    $opts[] = [(string) $f['id'], $o];
                }
            }
        }
        usort($opts, static fn (array $a, array $b): int => mb_strlen($b[1]) <=> mb_strlen($a[1]));
        // 项名里的字不算选项值（「老人满意度」里的「满意」）
        $masked = $text;
        $labels = [];
        foreach (DocRuleFields::root($bp->fields($source)) as $f) {
            $l = trim((string) preg_replace('/[（(][^）)]*[）)]/u', '', (string) ($f['label'] ?? '')));
            if (mb_strlen($l) >= 2) {
                $labels[] = $l;
            }
        }
        usort($labels, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        foreach ($labels as $l) {
            $masked = str_replace($l, str_repeat('■', mb_strlen($l)), $masked);
        }
        $out = [];
        foreach ($opts as [$fid, $o]) {
            $from = 0;
            while (($at = mb_strpos($masked, $o, $from)) !== false) {
                $before = mb_substr($masked, 0, $at);
                $after = mb_substr($masked, $at + mb_strlen($o));
                $masked = $before.str_repeat('□', mb_strlen($o)).$after;
                $from = $at + mb_strlen($o);
                // 「审批通过后 / 同意以后」是时机，不是选的值
                // 「复诊发现 / 复诊检查时」：值后面紧跟「发现 / 检查 / 当中 / 期间」是在说什么场合，不是选的值
                if (preg_match('/^(?:了)?(?:后|以后|之后|的时候|时|发现|检查|查出|中发现|期间|过程中|当中)/u', $after) === 1 || preg_match('/(?:审批|审核|审|批)$/u', $before) === 1) {
                    continue;
                }
                // 复测 F23（HK23 · B-S2）：「除了好评以外 / 除去好评」也是否定（说的是其余那几个值）
                $neg = preg_match('/(?:[不没未非别](?:是|为|选|选了|选的是|给|给了|打|打了|属于|算|填|填了)?|除了|除去|除)「?$/u', $before) === 1;
                if ($neg && ! $withNegated) {
                    continue;
                }
                $key = $fid.'|'.$o;
                $out[$key] = ['field' => $fid, 'value' => $o];
            }
        }

        return array_values($out);
    }

    /**
     * 复测 F23（HK23 · B-S2）：否定说法（不是 X / 除了 X / 非 X / 没选 X）= 同一个单选项里除 X 以外的全部值。
     * 只在话里说到的值全是否定、且都在同一个单选项上时算；认不准返回空。
     *
     * @return list<array{field: string, value: string}>
     */
    public static function complement(Blueprint $bp, string $source, string $text): array
    {
        $all = self::valuesIn($bp, $source, $text, true);
        $pos = self::valuesIn($bp, $source, $text);
        $negated = array_values(array_filter($all, static fn (array $v): bool => ! in_array($v, $pos, true)));
        if ($negated === [] || $pos !== [] || count(array_unique(array_column($negated, 'field'))) !== 1) {
            return [];
        }
        $fid = $negated[0]['field'];
        $f = DocRuleFields::byId(DocRuleFields::root($bp->fields($source)))[$fid] ?? null;
        if ($f === null) {
            return [];
        }
        $out = [];
        foreach (DocRuleFields::options($f) as $o) {
            $o = trim((string) $o);
            if ($o !== '' && ! in_array($o, array_column($negated, 'value'), true)) {
                $out[] = ['field' => $fid, 'value' => $o];
            }
        }

        return $out;
    }

    /** 几个值都落在同一个单选项上（且都不是否定说法）：按「填了 + 不是其余选项」整体配；配不全返回 null */
    private static function byValues(Blueprint $bp, string $source, string $core): ?array
    {
        $vals = self::valuesIn($bp, $source, $core);
        if (count($vals) < 2 || count(self::valuesIn($bp, $source, $core, true)) !== count($vals)
            || count(array_unique(array_column($vals, 'field'))) !== 1) {
            return null;
        }
        $fid = $vals[0]['field'];
        $f = DocRuleFields::byId(DocRuleFields::root($bp->fields($source)))[$fid] ?? null;
        if ($f === null) {
            return null;
        }
        $conds = DocRuleConditions::anyOf(array_map(static fn (array $v): array => ['field' => $fid, 'op' => 'eq', 'value' => $v['value']], $vals), [$fid => $f])[0];
        $eqs = array_filter($conds, static fn (array $c): bool => $c['op'] === 'eq');

        return $eqs !== [] ? null : $conds;
    }

    /**
     * 已配的条件没盖住的选项值（客户话里出现的）。
     *
     * @param  list<array{field: string, value: string}>  $vals
     * @return list<string>
     */
    public static function notCovered(Blueprint $bp, array $rule, array $vals): array
    {
        if ($vals === []) {
            return [];
        }
        $fields = DocRuleFields::byId(DocRuleFields::root($bp->fields((string) ($rule['source'] ?? ''))));
        $by = [];
        $covered = [];
        foreach ((array) ($rule['conditions'] ?? []) as $c) {
            if (! is_array($c)) {
                continue;
            }
            $fid = (string) ($c['field'] ?? '');
            $by[$fid][] = ['op' => (string) ($c['op'] ?? ''), 'value' => trim((string) ($c['value'] ?? ''))];
            if (in_array((string) ($c['op'] ?? ''), ['eq', 'in'], true)) {
                foreach (preg_split('/[,，、|]/u', trim((string) ($c['value'] ?? ''))) ?: [] as $v) {
                    $covered[$fid][] = trim($v);
                }
            }
        }
        foreach ($by as $fid => $cs) {
            // 「填了 + 不是 X」或只写了「不是 X」：其余选项都算盖住
            $ops = array_values(array_unique(array_column($cs, 'op')));
            if (in_array('ne', $ops, true) && array_diff($ops, ['ne', 'not_empty']) === [] && isset($fields[$fid])) {
                foreach (array_diff(DocRuleFields::options($fields[$fid]), array_column($cs, 'value')) as $v) {
                    $covered[$fid][] = trim((string) $v);
                }
            }
        }
        $miss = [];
        foreach ($vals as $v) {
            if (! in_array($v['value'], $covered[$v['field']] ?? [], true)) {
                $miss[] = $v['value'];
            }
        }

        return array_values(array_unique($miss));
    }

    /** 条件那段话：认得出条件小句就用它，认不出用生成动作前面的最后一小句（没有生成动作返回空） */
    public static function condText(string $said): string
    {
        $phrase = self::phrase($said);
        if ($phrase !== null) {
            return $phrase;
        }
        $head = self::head($said);
        if ($head === $said) {
            return '';
        }
        $parts = array_values(array_filter(array_map('trim', preg_split('/[，,；;。]+/u', $head) ?: []), static fn (string $p): bool => $p !== ''));

        return (string) end($parts);
    }

    /**
     * 复测 F21（HK21 · G-1）：条件说的是明细（子表）里的单选项（「收货结果是短少或拒收」）：
     * 返回那一项和对上的值；对不上返回 null。
     *
     * @return array{id: string, label: string, values: list<string>}|null
     */
    public static function detailHit(Blueprint $bp, string $source, string $text): ?array
    {
        $text = self::norm($text);
        if (trim($text) === '') {
            return null;
        }
        $all = $bp->fields($source);
        $rootIds = array_column(DocRuleFields::root($all), 'id');
        foreach ($all as $f) {
            if (! is_array($f) || in_array((string) ($f['id'] ?? ''), $rootIds, true) || ! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                continue;
            }
            $label = trim((string) ($f['label'] ?? ''));
            $hit = [];
            foreach (DocRuleFields::options($f) as $o) {
                if (mb_strlen((string) $o) >= 2 && str_contains($text, (string) $o) && preg_match('/[不没未非别](?:是|为|选)?'.preg_quote((string) $o, '/').'/u', $text) !== 1) {
                    $hit[] = (string) $o;
                }
            }
            if ($hit !== [] && (($label !== '' && str_contains($text, $label)) || count($hit) >= 2)) {
                return ['id' => (string) $f['id'], 'label' => $label, 'values' => $hit, 'options' => array_map('strval', DocRuleFields::options($f))];
            }
        }

        return null;
    }

    /**
     * 复测 F21（HK21 · G-1）：表头上按明细算出来的「是否…」项（公式一路引到明细那一项、且写着说的那几个值）——能当生成条件。
     *
     * @param  array{id: string, label: string, values: list<string>}  $detail
     * @return array{id: string, label: string}|null
     */
    public static function flagFor(Blueprint $bp, string $source, array $detail): ?array
    {
        $all = $bp->fields($source);
        $formula = [];
        foreach ($all as $f) {
            if (is_array($f)) {
                $ft = trim((string) ($f['specialSettings']['formulaText'] ?? ''));
                $formula[trim((string) ($f['label'] ?? ''))] = $ft !== '' ? $ft : trim((string) ($f['specialSettings']['defaultFormulaText'] ?? ''));
            }
        }
        foreach (DocRuleFields::root($all) as $f) {
            if (! in_array((string) ($f['type'] ?? ''), DocRuleFields::CHOICE, true)) {
                continue;
            }
            $opts = array_map(static fn ($o): string => trim((string) $o), DocRuleFields::options($f));
            if (! in_array('是', $opts, true) || ! in_array('否', $opts, true)) {
                continue;
            }
            $text = (string) ($formula[trim((string) ($f['label'] ?? ''))] ?? '');
            if ($text === '') {
                continue;
            }
            // 公式里引到的项再展开几层（是否生成退货 ← 退货行数 ← 需退货标记 ← 收货结果）
            for ($depth = 0; $depth < 4; $depth++) {
                $text = (string) preg_replace_callback('/\[([^\]]+)\]/u', static function (array $m) use ($formula): string {
                    $name = (string) preg_replace('/^.*-/u', '', $m[1]);
                    $sub = (string) ($formula[$m[1]] ?? $formula[$name] ?? '');

                    return $sub !== '' ? '('.$sub.')' : '{'.$m[1].'}';
                }, $text);
            }
            if ($detail['label'] === '' || ! str_contains($text, $detail['label'])) {
                continue;
            }
            // 公式里写到的那几个值，要正好是客户说的那几个（说「拒收」、公式算的是「短少或拒收」就不是一回事）
            $inFormula = array_values(array_filter((array) ($detail['options'] ?? $detail['values']), static fn (string $o): bool => str_contains($text, '"'.$o.'"')));
            sort($inFormula);
            $said = $detail['values'];
            sort($said);
            if ($inFormula === $said) {
                return ['id' => (string) $f['id'], 'label' => (string) ($f['label'] ?? '')];
            }
        }

        return null;
    }

    /**
     * 复测 F21（HK21 · G-1）：条件说的是明细里的单选项、表头有按它算的「是否…」项：用「是否… = 是」当条件。
     *
     * @return list<array{field: string, op: string, value: string}>|null
     */
    public static function viaFlag(Blueprint $bp, string $source, string $said): ?array
    {
        $detail = self::detailHit($bp, $source, self::condText($said));
        $flag = $detail !== null ? self::flagFor($bp, $source, $detail) : null;

        return $flag === null ? null : [['field' => $flag['id'], 'op' => 'eq', 'value' => '是']];
    }

    /** 生成动作前面那一段（「…，后面就补一张补送单」→「…，」） */
    private static function head(string $said): string
    {
        $at = RuleTrigger::verbAt($said);
        if ($at === null && preg_match('/(?:就|则|便)?\s*(?:自动|回头|后面|随后)?\s*(?:给|帮)?\s*(?:生成|新建|新开|创建|产生|下推|补|开|出|建)\s*(?:一张|一份|一个|一条|张|份|个|条)/u', $said, $m, PREG_OFFSET_CAPTURE) === 1) {
            $at = (int) $m[0][1];
        }
        // 复测 F20（HK20 · S-4）：不带量词、要生成的单名不带「单」字（「…就生成材料采购申请」「…立马生成病危通知」）
        if ($at === null && preg_match('/(?:就|则|便|立马|马上|立刻|立即|随即|当即|即刻)\s*(?:给|帮)?\s*(?:生成|新建|创建|新开|开|出|建|补)/u', $said, $m, PREG_OFFSET_CAPTURE) === 1) {
            $at = (int) $m[0][1];
        }
        if ($at === null && preg_match('/自动/u', $said, $m, PREG_OFFSET_CAPTURE) === 1) {
            $at = (int) $m[0][1];
        }

        return $at === null ? $said : substr($said, 0, $at);
    }
}
