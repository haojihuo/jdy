<?php

namespace App\Domain\Generation\DocRules;

/**
 * 复测 F17（HK17 · S-B1）：不带「自动」二字的生成规则说法。
 *
 * 「印完质检不合格的，回头给开一张返工单」「验收不合格就开张退货单」「超期没还的，出一张催还单」——
 * 以前只认「自动生成 / 自动出 / …完成后生成」，这些整条漏掉：规则没建、回复也没提。
 *
 * 规则认法（says）：前面是一个条件或时机（「…的，」或「就 / 回头 / 再…」前面有 的 / 完 / 后 / 不合格…），
 * 接着「(给 / 帮) 开 / 补 / 出 / 建 / 生成 / 新建 / 起 / 转 / 下推」+ 量词（一张 / 张 / 一份…）+ 单据（…单 / 表 / 记录 / 工单 / 报告…）。
 * 「出一张汇总表 / 统计表 / 报表」是报表，不算；没有量词的「开单」「出库单」不算；前面没有条件的「客户来询价就出一张报价单」不算。
 *
 * 规则认不出、但句子像是这种结构（loose）时，由 SaidParse 在已有的追问调用里顺带让模型抽一次（见 SaidParse），
 * 模型也抽不出就照实问客户，不假装做到、也不静默漏掉。纯规则、不调模型。
 */
final class RuleTrigger
{
    /** 要生成的那张：…单 / 表 / 记录…；「汇总表 / 统计表 / 报表 / 明细表」是报表；「□」是已有单据名被抹掉后的占位 */
    private const OBJ = '[^，,。；;！!？?\n]{0,10}?(?:单|(?<!报)(?<!汇总)(?<!统计)(?<!分析)(?<!明细)(?<!对账)表|记录|工单|草稿|报告|任务单|□)(?![号码头据位子里上中内])';

    // 复测 F23（HK23 · H23-S3）：弄 / 搞 / 整 / 派 + 一张（「差评的必须要弄一张返洗单」）
    private const VERB = '(?:生成|新建|创建|新开|开|补|出|建|起|转|下推|弄|搞|整|派)';

    private const MEASURE = '(?:一张|一份|一个|一条|张|份|个|条)';

    /** 引出动作的词：「…的，」「就」「回头」「再」「马上」「提交以后，」… */
    // 复测 F20（HK20 · S-4）：立马 / 立即 / 随即 / 当即 / 即刻 / 赶紧（「…松动了，立马生成返修单」）
    // 复测 F21（HK21 · S3 / S4）：赶快 / 抓紧 / 尽快 / 第一时间 / 及时；「是中评还是差评都开一张」的「都」（同一小句里前面要有条件）
    private const LEAD = '(的话[，,]?|的[，,]?|就|便|则|即|回头|随后|然后|马上|立马|立刻|立即|随即|当即|即刻|赶紧|赶快|抓紧|尽快|第一时间|及时|当场|速速|火速|务必|必须|再|都|一律|(?:以后|之后|后)[，,]?|(?:时|的时候)[，,])';

    /** 复测 F20（HK20 · S-4）：动作前可带的时间副词（「的话立马生成」「就马上开」） */
    // 复测 F22（HK22 · S6）：速速 / 火速 / 务必 / 必须 / 需要 / 一定要（「差评的务必生成返洗单」「差评的需要生成返洗单」）
    // 复测 F23（HK23 · H23-S3）：客气话「麻烦（您）/ 劳烦 / 劳驾 / 请」可以在副词前面（「差评的麻烦立刻生成返洗单」）
    // 复测 F24（HK24 · B-S2）：「帮忙搞一张 / 帮着开一张」的「帮忙 / 帮着」也是客气话（见 says 里的前缀）
    private const SOON = '(?:麻烦您|麻烦你|麻烦|劳烦|劳驾|请)?\s*(?:立马|马上|立刻|立即|随即|当即|即刻|赶紧|赶快|抓紧|尽快|第一时间|及时|当场|速速|火速|务必要|务必|必须要|必须|一定要|需要|需)?';

    /**
     * 复测 F19（HK19 · S-A3）：不带量词时要生成的那张必须是个像样的单据名（两个字以上 + 单 / 表 / 记录…）：
     * 「就开返洗单」「就生成返修单」。「出库单」「开工单」这种动词和名字连在一起的不算（单字 + 单）。
     */
    private const NAMED_OBJ = '(?:(?![给帮再就都也了的])[\x{4e00}-\x{9fa5}]){2,8}?(?:单|(?<!报)(?<!汇总)(?<!统计)(?<!分析)(?<!明细)(?<!对账)表|记录|报告)(?![号码头据位子里上中内])';

    /** 前面那一段像条件 / 时机（就 / 回头 / 再 前面要有） */
    private const CONDITION = '/(?:的|完|后|了|时|过|不合格|不良|异常|有问题|通过|结束|差异|超期|过期|逾期|坏|退回|驳回|投诉|不满意|报废|损坏|差评|中评|不是|遇到|碰到|碰上|赶上|遇上|要是|如果|只要|一旦|的话|松动|脱落|破损|不对)/u';

    /** 不带量词、前面是「…的」时，那一段要像在说一种情况（「评价是差评的」），不是一般的定语（「要填的出车检查单」） */
    // 复测 F23（HK23 · B-S2）：「非好评的 / 除了好评的」也是在说一种情况
    private const STATE = '/说|选|是|为|出现|发现|不|没|未|非|除|超|差|坏|蔫|烂|破|损|异常|问题|投诉|错|漏|少于|多于|低于|高于|大于|小于|松|脱/u';

    /**
     * @param  list<string>  $names  复测 F20（HK20 · S-4）：目录里的表名——要生成的那张按表名认，不要求以「单」结尾（「材料采购申请」「病危通知」）
     */
    public static function says(string $s, array $names = []): bool
    {
        $re = '/'.self::LEAD.'\s*'.self::SOON.'\s*(?:给我|帮我|帮忙给|帮忙|帮着|给|帮|再|就|都|也|要|就要|得|提前|自动|直接|立即|顺手)?\s*(?:给|帮)?\s*'.self::VERB.'\s*'.self::MEASURE.self::obj($names).'/u';
        $all = [];
        if (preg_match_all($re, $s, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            $all = $found;
        }
        // 复测 F19（HK19 · S-A3）：不带量词——「…就生成返修单」「就开返洗单」「评价是差评的，开返洗单」
        if (preg_match_all(self::bareRe($names), $s, $bare, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) > 0) {
            foreach ($bare as $m) {
                $lead = (string) $m[1][0];
                $clause = (string) preg_replace('/^.*[。；;！!？?\n]/u', '', substr($s, 0, (int) $m[0][1]));
                // 复测 F20（HK20 · S-4）：「…的话」本身就是条件（「精神状态萎靡的话立马生成病危通知」），不再要求有状态词
                if (str_starts_with($lead, '的') && ! str_starts_with($lead, '的话') && preg_match(self::STATE, $clause) !== 1) {
                    continue;
                }
                $all[] = $m;
            }
        }
        if ($all === []) {
            return false;
        }
        foreach ($all as $m) {
            $lead = (string) $m[1][0];
            $head = substr($s, 0, (int) $m[0][1]);
            // 「不要 / 不用 / 别」开：否定的不算
            if (preg_match('/(?:不用|不要|不需要|别|无需|先不|不必)\s*$/u', $head) === 1) {
                continue;
            }
            if (str_starts_with($lead, '的')) {
                if (mb_strlen(trim($head)) >= 2) {
                    return true;
                }

                continue;
            }
            // 复测 F19（HK19 · G-A4）：「取衣评价提交以后，开一张返洗单」——「…以后 / 之后」本身就是时机，前面有事由就算
            if (preg_match('/^(?:以后|之后|后)/u', $lead) === 1) {
                $clause = (string) preg_replace('/^.*[。；;！!？?\n]/u', '', $head);
                if (mb_strlen(trim($clause)) >= 2) {
                    return true;
                }

                continue;
            }
            // 就 / 回头 / 再：同一小句里前面要有条件或时机（「客户来询价就出一张报价单」不算）
            $clause = (string) preg_replace('/^.*[。；;！!？?\n]/u', '', $head);
            if (preg_match(self::CONDITION, $clause) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * 像生成规则、但规则认不准的（给模型兜底用）：有「开 / 补 / 出 / 生成 / 建 / 弄 / 搞 / 起 + 一张…单」，
     * 或者有「…跟过去 / 带过去」这种带值说法。
     */
    /** 不带量词的说法（「就生成返修单」）；动词限 生成 / 开 / 出 / 建 / 新建 / 创建 / 新开 / 补 */
    private static function bareRe(array $names = []): string
    {
        $named = self::nameAlt($names);

        return '/'.self::LEAD.'\s*'.self::SOON.'\s*(?:给我|帮我|帮忙给|帮忙|帮着|给|帮|再|就|都|也|要|就要|得|自动|直接|立即|顺手)?\s*(?:给|帮)?\s*(生成|新建|创建|新开|开|出|建|补|派|弄|搞)\s*(?:'.self::NAMED_OBJ.($named !== '' ? '|'.$named : '').')/u';
    }

    /** 要生成的那张（带量词时）：…单 / 表 / 记录…，或目录里的表名 */
    private static function obj(array $names): string
    {
        $named = self::nameAlt($names);

        return $named === '' ? self::OBJ : '(?:'.self::OBJ.'|[^，,。；;！!？?\n]{0,4}?'.$named.')';
    }

    /**
     * 复测 F20（HK20 · S-4）：目录表名（及去掉「单 / 表 / 书 / 通知单…」尾巴、至少三个字的叫法）拼成的正则片段，长的在前。
     *
     * @param  list<string>  $names
     */
    public static function nameAlt(array $names): string
    {
        $alts = [];
        foreach ($names as $n) {
            $n = trim((string) $n);
            if (mb_strlen($n) < 3) {
                continue;
            }
            $alts[] = $n;
            $short = (string) preg_replace('/(?:单|表|书|单据)$/u', '', $n);
            if ($short !== $n && mb_strlen($short) >= 3) {
                $alts[] = $short;
            }
        }
        $alts = array_values(array_unique($alts));
        usort($alts, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return $alts === [] ? '' : '(?:'.implode('|', array_map(static fn (string $a): string => preg_quote($a, '/'), $alts)).')(?![号码头据位])';
    }

    public static function loose(string $s): bool
    {
        if (preg_match('/(?:就|便|则)\s*(?:给|帮)?\s*(?:生成|新建|创建|新开|开|出|建|补)\s*'.self::NAMED_OBJ.'/u', $s) === 1) {
            return true;
        }
        if (preg_match('/(?:开|补|出|生成|建|弄|搞|起|做|转|整)\s*'.self::MEASURE.self::OBJ.'/u', $s) === 1) {
            return preg_match('/的|就|完|后|时|不合格|异常|回头/u', $s) === 1;
        }

        return preg_match('/跟过去|跟着过去|带过去|带过来|带到/u', $s) === 1 && preg_match('/单|表|记录/u', $s) === 1;
    }

    /** 引出生成动作的那个位置（DocRuleAnswers::ends 按它切来源 / 目标）；没有返回 null */
    public static function verbAt(string $s, array $names = []): ?int
    {
        $re = '/'.self::LEAD.'\s*'.self::SOON.'\s*(?:给我|帮我|帮忙给|帮忙|帮着|给|帮|再|就|都|也|要|就要|得|提前|自动|直接|立即|顺手)?\s*(?:给|帮)?\s*('.substr(self::VERB, 3, -1).')\s*'.self::MEASURE.self::obj($names).'/u';
        if (! self::says($s, $names)) {
            return null;
        }
        if (preg_match($re, $s, $m, PREG_OFFSET_CAPTURE) === 1) {
            return (int) $m[2][1];
        }
        // 复测 F19：不带量词的那种
        if (preg_match(self::bareRe($names), $s, $m, PREG_OFFSET_CAPTURE) === 1) {
            return (int) $m[2][1];
        }

        return null;
    }
}
