<?php

namespace App\Domain\Generation\Followthrough;

use App\Domain\Generation\Blueprint\Blueprint;

/**
 * 复测 F11 · 阻塞②：客户点名的审批要求（谁审 + 金额 / 数量档位），抽出来、拿蓝本核对。
 *
 * 以前角色靠固定词表（主管 / 经理 / 负责人…），「门店店长审批」「财务经理签批」抽不出来，后面的核对全跳过，
 * 能力匹配就判了「满足」；「部门经理和财务主管确认」抽成「理和财务主管」；金额档位（超过 3000 vs 实际 5000/1000）没人核。
 *
 * 现在：
 *  - 角色按通用职务后缀认（…长 / …主管 / …经理 / …负责人 / …总监 / …专员 / …员 / …主任 / 老板 / 领导…），
 *    先在审批动词（审批 / 审核 / 批准 / 签批 / 签字确认 / 把关 / 批…）前面截一段，按「和 / 与 / 及 / 、/ 或」切开，
 *    每段再从最后一个边界词（要 / 需 / 由 / 找 / 给 / 的 / 元…）之后取，不会切进职务名里；
 *  - 档位：超过 / 高于 / 大于 / 满 / 达到 / 以上 / 低于 / 不足 / 不超过 / 以下 + 数（3000、1万、五千）+ 单位（元 / 件 / 台…）；
 *  - 核对（check）只有三种结论：ok 做到、unmet 确定没做到（蓝本里确实找不到）、unsure 认不准（不打勾，也不说没做到）。
 * 纯规则、不调模型。
 */
final class ApprovalWish
{
    /** 审批意图的动词（「签字确认」「签批」「把关」「点头」都算） */
    // 复测 F16（HK16 · S-B1）：口语审批说法系统整理——拍板 / 拍个板 / 定夺 / 签个字 / 签一下 / 单字「审」「签」「定」（「院长签」「老板定」）。
    // 单字的有排除：审计、签到 / 签收 / 标签、定期 / 确定（「定」只认紧跟在职务后缀后面的：「老板定」「经理定」）
    // 复测 F17（HK17 · B-G1）：「业务主管看一眼就行」——「看一眼 / 看一下 / 看看 / 瞅一眼」后面紧跟「就行 / 即可…」才算审批（「老板要能看一下报表」不算）
    public const VERB = '审批|审核|审签|签批|批准|核准|复核|会签|签字确认|签名确认|签个字|签下字|签一下|签字|签名|确认|拍板|拍个板|定夺|把关|把个关|把把关|过目|过个目|点头|点个头|(?:看|瞅|过)(?:一眼|一下|看)(?=就行|就可以|即可|就好|就够|就成|放行|同意|通过)|同意|批示|批复|验收|批(?![量次号发准示复])|审(?![计美讯判])|(?<![标书抽求])签(?![到收约订署发证单章名字批个下一合])|(?<=[长总监管理任板导])定(?![期时额价位做制金义向点])|(?<=[长总监管理任板导])来定(?![期时额价位做制金义向点])';

    /** 职务后缀：长名在前（「总经理」先于「经理」，「负责人」先于「人」） */
    private const SUFFIX = '负责人|管理员|店主|掌柜|东家|老板娘|老总|总经理|副总经理|董事长|总监|主管|经理|主任|专员|老板|领导|上级|副总|总裁|会计|出纳|工程师|技师|店长|厂长|部长|组长|班长|科长|处长|院长|校长|站长|所长|队长|行长|社长|局长|主席|秘书|法务|仓管|库管|财务|长|员';

    /** 从这些词之后才是角色（「要门店店长」「需车间主管」「由质量负责人」「订单的店长」「3000元店长」） */
    private const BOUNDARY = '改成|改为|换成|换为|变成|设为|压缩为|压成|保留|保持|留着|加一步|加一个|加个|加上|增加|添加|「|『|“|"|→|->|＞|>|需要|必须|得要|要求|还要|要|需|须|由|归|经过|经由|让|请|得|给|找|交给|交由|转给|报给|上报|走|转|报|送|先|再|然后|之后|以后|的|是|元|块|件|个|天|小时|以上|以下|以内|往上|往下|朝上|开外|上万|过万|破万|超万|过千|超过|高于|低于|大于|小于|达到|都|则|就|，|,|：|:|。';

    /** 弱动词（确认 / 签字 / 同意 / 验收…）只认管理类的角色：「收货员确认数量」「质检员签字」不是审批 */
    private const WEAK_VERB = '/^(?:确认|签字确认|签名确认|签个字|签下字|签一下|签字|签名|签|同意|过目|过个目|过过目|点头|点个头|验收|定|看一眼|看一下|看看|瞅一眼|瞅一下|瞅瞅|瞧瞧|瞧一眼|过一眼|过一下)$/u';

    private const MANAGER = '/(?:法务|店主|掌柜|东家|老板娘|老总|负责人|总经理|董事长|总监|主管|经理|主任|老板|领导|上级|副总|总裁|长)$/u';

    /** 以后缀结尾但不是人的 */
    /** 复测 F19（HK19 · G-A3）：角色前面的单子大小修饰词（「小单子店长」「大单子前台主管」）不是角色名的一部分 */
    private const MODIFIER = '大单子的?|小单子的?|大单的?|小单的?|大额的?|小额的?|单子的?|金额大的|金额小的|大的|小的';

    private const NOT_ROLE = '/^(?:人员|成员|会员|学员|全员|动员|员|长|上级|领导|这一步|工作人员|相关人员|所有人员|全体人员)$/u';

    /**
     * 复测 F18（HK18 · G-A3，原则 P1）：门槛语境里的「看看 / 看一下 / 瞧瞧 / 过一下 / 把关 / 过目」也是审批动词——
     * 只在同一小句里有金额（数字、中文数、「大几千」这类量级词）、又点了人时才算（「老板要能看看报表」不算）。
     */
    public const LOOK = '看看|看一下|看一眼|瞧瞧|瞧一眼|瞅瞅|瞅一眼|瞅一下|过一下|过一眼|过过目|把把关|把个关|把关|过目';

    /** 复测 F24（HK24 · B-S1）：分档语境里「物业经理看 / 店长管 / 主管负责」也是审批（紧跟在职务名后面才算） */
    private const TIER_VERB = '(?<=[长总监管理任板导员计纳])(?:负责|看|管)(?![板到见守住护理家账钱着得出好])';

    /**
     * 复测 F18（HK18 · S-A1，原则 P1）：没有确数、说不清边界的金额说法——「大几千」「小几百」「好几万」「小一万」「三五千」「几百」
     * 「五千左右 / 上下 / 出头 / 来块」「差不多 / 大概 五千」「五千多」。这类话里点了审批人，核对一律认不准（绝不判满足），交给模型兜底或问客户。
     */
    public const VAGUE = '/[大小好]几[十百千万]|几[十百千万]|小[一二两]?[万千](?![0-9一二两三四五六七八九十])|[一二两三四五六七八九][一二两三四五六七八九][十百千万]|[十百千万][把来]块|[0-9一二两三四五六七八九十百千万]\\s*(?:块钱|块|元)?\\s*(?:上下|左右|前后|出头|附近|来块|多块|多元|来万|多(?![少久长])|来(?![的了说]))|(?:差不多|大概|大约|约莫|估计|大致|约)\\s*(?:超过|超出|高于|低于|不到|不超过|过了|上了|过|满|达到|在)?\\s*[0-9一二两三四五六七八九十百千万]/u';

    // ---------- 抽取 ----------

    /**
     * 一句话里的审批要求：每条 {roles, op, number, unit, subject, said}。
     * 没有角色、也没有档位的不算；「不需要 / 不用」审批的跳过。
     *
     * @return list<array{roles: list<string>, op: ?string, number: ?float, unit: string, subject: string, said: string}>
     */
    public static function wishes(string $text): array
    {
        $out = [];
        foreach (self::sentences($text) as $clauses) {
            // 复测 F13（HK13 阻塞①）：「药品报损不超过两千元由组长审批，超过的要院长审批」——后半句省了主语和金额，
            // 以前抽成 {院长, 无档位, 无单据}，核对就在全系统找院长（采购计划里有）判了 ok。
            // 现在同一句里的后半句承接前半句：单据（context）、金额、方向取反（不超过 2000 → 超过 2000）。
            $prev = null;
            $prevUnsure = false;
            foreach ($clauses as $clause) {
                if (preg_match('/不需要|不用|无需|不要|免(?:审|批)/u', $clause) === 1) {
                    continue;
                }
                if (! self::approvalClause($clause)) {
                    continue;
                }
                $roles = self::rolesIn($clause);
                $tier = self::tier($clause);
                // 复测 F18（原则 P1）：话里的金额说不清边界（「大约超过五千」「五千多」）——数认出来了也不算门槛，认不准
                $vague = self::vague($clause);
                if ($vague && $tier !== null && $roles !== []) {
                    $tier = null;
                }
                $inherited = false;
                if ($tier === null && $prev !== null && ($prev['number'] ?? null) !== null && ($side = self::ellipsis($clause)) !== null) {
                    $tier = ['op' => self::complement((string) $prev['op'], $side), 'number' => $prev['number'], 'unit' => (string) $prev['unit'], 'subject' => (string) $prev['subject']];
                    $inherited = true;
                }
                // 复测 F18：「上了八千先让店长看一眼，再给老板过目」——「再 / 然后 / 接着…」开头、没说金额的后半句是同一档里的下一步，档位照前半句
                if ($tier === null && ! $vague && $prev !== null && ($prev['number'] ?? null) !== null && $prev['said'] !== $clause
                    && preg_match('/^(?:再|然后|之后|接着|随后|最后|并且|并|还要|还得|另外再)/u', $clause) === 1 && ! self::hasAmount($clause)) {
                    $tier = ['op' => (string) $prev['op'], 'number' => $prev['number'], 'unit' => (string) $prev['unit'], 'subject' => (string) $prev['subject']];
                    $inherited = true;
                }
                if ($roles === [] && $tier === null) {
                    continue;
                }
                // 复测 F17（HK17 · G-A1）：点了人、话里也有金额，门槛却没认出来（新说法）——记下「门槛认不准」，核对绝不判满足
                // 复测 F18（HK18 · S-A1，原则 P1）：「大几千」「小几百」「三五千」这类量级词也算「有金额」——认不出确数就是门槛认不准
                $tierUnsure = $tier === null && $roles !== [] && (self::hasAmount($clause) || $vague);
                // 复测 F16（HK16 · S-B1）：「两千块以下护士长签字就行，两千以上得院长拍板」——同一个数一档「以下」一档「以上」，
                // 边界只归前一档（> 2000），单位沿用前半句
                // 复测 F17（HK17）：「满一万 / 达到一万 / 不低于一万」明说含边界，不改（≤ 一万 和 满一万 重叠时由 check 判认不准）
                if (! $inherited && $tier !== null && $prev !== null && (float) $prev['number'] === (float) $tier['number'] && ($tier['op'] !== 'gte' || ($tier['loose'] ?? false))) {
                    if ($prev['op'] === 'lte' && $tier['op'] === 'gte') {
                        $tier['op'] = 'gt';
                        $tier['exact'] = false;
                    } elseif ($prev['op'] === 'gte' && $tier['op'] === 'lte') {
                        $tier['op'] = 'lt';
                        $tier['exact'] = false;
                    }
                    if (($tier['unit'] ?? '') === '') {
                        $tier['unit'] = (string) $prev['unit'];
                    }
                }
                $context = '';
                if ($prev !== null && ($inherited || ($tier !== null && ($tier['subject'] ?? '') === ''))) {
                    // 主语跟着前半句走（「2000元以上的还要院长审批」「超出部分由总经理审批」）
                    $context = (string) ($prev['context'] !== '' ? $prev['context'] : $prev['said']);
                    if (($tier['subject'] ?? '') === '') {
                        $tier['subject'] = (string) $prev['subject'];
                    }
                    $inherited = true;
                }
                $wish = [
                    'roles' => $roles,
                    'op' => $tier['op'] ?? null,
                    'number' => $tier['number'] ?? null,
                    'unit' => $tier['unit'] ?? '',
                    'subject' => $tier['subject'] ?? '',
                    'said' => $clause,
                    'context' => $context,
                    'inherited' => $inherited,
                    // 复测 F22（HK22 · B-G3）：前半句门槛认不准时，后半句「三千以上」单独定不了边界归哪边，也按认不准
                    'tier_unsure' => ($tierUnsure && ! $inherited) || ($prevUnsure && $tier !== null && ($tier['edge'] ?? false) === true && $roles !== []),
                    'exact' => ! $inherited && ($tier['exact'] ?? false) === true,
                ];
                $prevUnsure = $prevUnsure || ($tierUnsure && ! $inherited);
                $out[] = $wish;
                if ($wish['number'] !== null) {
                    $prev = $wish;
                }
            }
        }

        return $out;
    }

    /** 复测 F17：小句里有没有一个金额 / 数量（「一万」「5000」「两千块」「过万」）——有数又认不出档位，就是门槛认不准 */
    public static function hasAmount(string $clause): bool
    {
        $clause = self::digitsWord(self::upper($clause));

        return preg_match('/[0-9]{2,}|[0-9]\s*[百千万]|[一二两三四五六七八九十][一二两三四五六七八九十百千万]*[百千万]|[百千万](?:块|元)|(?:过|破|超|上)[万千]/u', $clause) === 1
            || self::vague($clause);
    }

    /**
     * 复测 F19（HK19 · S-A1）：「X 位数」换成数：N 位数 = 10^(N-1)（「五位数」= 10000、「四位数」= 1000），
     * 「超过五位数」「过了五位数」「五位数以上」「五位数以内」都按 10000 这条线认。没有「位数」的原样返回。
     */
    public static function digitsWord(string $text): string
    {
        if (! str_contains($text, '位数')) {
            return $text;
        }
        $n = static function (string $raw): ?int {
            if (preg_match('/^[0-9]+$/', $raw) === 1) {
                return (int) $raw;
            }
            $v = self::number($raw);

            return $v !== null ? (int) $v : null;
        };

        return (string) preg_replace_callback('/([0-9]{1,2}|[一二两三四五六七八九十]{1,2})\s*位数/u', static function (array $m) use ($n): string {
            $d = $n($m[1]);

            return $d !== null && $d >= 1 && $d <= 12 ? (string) (10 ** ($d - 1)) : $m[0];
        }, $text);
    }

    /** 复测 F18（原则 P1）：话里有没有说不清边界的金额（见 VAGUE） */
    public static function vague(string $clause): bool
    {
        return preg_match(self::VAGUE, $clause) === 1;
    }

    /**
     * 复测 F18（原则 P1）：这一小句是不是在说审批——有审批动词；或者有「看看 / 把关 / 过目」这类说法，同时有金额（门槛语境）。
     */
    public static function approvalClause(string $clause): bool
    {
        if (preg_match('/(?:'.self::VERB.')/u', $clause) === 1) {
            return true;
        }

        if (self::askedRoles($clause) !== []) {
            return true;
        }

        return preg_match('/(?:'.self::LOOK.'|'.self::TIER_VERB.')/u', $clause) === 1 && (self::hasAmount($clause) || self::sized($clause));
    }

    /** 复测 F19（HK19 · G-A3）：说单子大小的词（「大额的」「大单子」「金额不大的」）——和金额一样，是门槛语境 */
    public static function sized(string $clause): bool
    {
        return preg_match('/大额|小额|大单|小单|金额(?:不)?[大小]|金额不小|数额(?:不)?[大小]|钱多|钱少|超出[^，,。]{0,6}权限|权限以外|权限之外/u', $clause) === 1;
    }

    /**
     * 复测 F19（HK19 · G-A3）：「找老板 / 交给老板 / 报老板（批 / 定 / 签字）」——审批的人在动词后面。
     * 只在门槛语境（有金额、单子大小、超出权限）或后面紧跟审批动词时算，「有事找店长」不算。
     *
     * @return list<string>
     */
    private static function askedRoles(string $clause): array
    {
        // 复测 F24（HK24 · B-S1）：「五千以下归物业经理」——归 + 人（只在门槛语境里算，见下）
        if (preg_match_all('/(?:找|交给|交由|报给|上报给|转给|归)\s*((?:(?![要的是由给让找把和与及、])[\x{4e00}-\x{9fa5}]){0,5}?(?:'.self::SUFFIX.'))(?=(来定|定夺|定|批|审|签字|签个字|签|过目|过一下|看一下|看看|拍板|点头|处理|就行|$|[，,。；;的]))/u', $clause, $m, PREG_SET_ORDER) === 0) {
            return [];
        }
        $out = [];
        foreach ($m as $hit) {
            $role = (string) $hit[1];
            $next = (string) ($hit[2] ?? '');
            $ctx = self::hasAmount($clause) || self::sized($clause) || preg_match('/^(?:来定|定夺|定|批|审|签字|签个字|签|过目|拍板|点头)$/u', $next) === 1;
            if ($ctx && str_starts_with((string) $hit[0], '归') && ! self::hasAmount($clause) && ! self::sized($clause)) {
                $ctx = false;
            }
            if (! $ctx || ! self::isRole($role)) {
                continue;
            }
            $role = (string) preg_replace('/^(?:'.self::MODIFIER.')/u', '', $role);
            if (self::isRole($role) && ! in_array($role, $out, true)) {
                $out[] = $role;
            }
        }

        return $out;
    }

    /** 省了金额的档位说法：up =「超过的 / 以上 / 超出部分 / 更高的」，down =「以下的 / 不到的」；有数字的不算 */
    private static function ellipsis(string $clause): ?string
    {
        if (preg_match('/[0-9]|[一二两三四五六七八九十百千万]+\s*(?:元|块|件|个|台|万|克|千克|公斤|吨|斤|升|毫升|小时|天|瓶|箱)/u', $clause) === 1) {
            return null;
        }
        // 复测 F23（HK23 · B-G2）：「其余 / 其他 / 剩下的」= 前半句那一档以外的另一档
        if (preg_match('/^(?:但是?|而)?(?:其余|其他|其它|剩下|剩余|另外|别的|除此之外|此外|否则)(?:的|情况|的情况|部分)?/u', $clause) === 1) {
            return 'rest';
        }
        $lead = '^(?:但是?|而|若|如果|要是|凡是|当|是|金额|费用)?';
        if (preg_match('/'.$lead.'(?:超过|超出|高于|大于|多于|以上|更多|更高|更大|多出|再多)(?:的|部分|了|时|者|这个数|这个金额)?/u', $clause) === 1) {
            return 'up';
        }
        if (preg_match('/'.$lead.'(?:不超过|低于|小于|少于|不足|不到|以下|以内)(?:的|部分|时|者)?/u', $clause) === 1) {
            return 'down';
        }

        return null;
    }

    /** 前半句「不超过 2000」，后半句「超过的」→ 超过 2000（gt）；前半句「低于 1 万」→「以上」= 不低于（gte）。档位边界不重叠 */
    private static function complement(string $prevOp, string $side): string
    {
        if ($side === 'rest') {
            return match ($prevOp) {
                'lt' => 'gte',
                'lte' => 'gt',
                'gt' => 'lte',
                default => 'lt',
            };
        }
        if ($side === 'up') {
            return match ($prevOp) {
                'lt' => 'gte',
                default => 'gt',
            };
        }

        return match ($prevOp) {
            'gte' => 'lt',
            default => 'lte',
        };
    }

    /**
     * 只要角色：和老接口 ApprovalAnswers::roles 一样的形状（一句里点了两个人就出两条）。
     *
     * @param  list<string>  $answers
     * @return list<array{role: string, said: string}>
     */
    public static function roles(array $answers): array
    {
        $out = [];
        foreach ($answers as $said) {
            $said = (string) $said;
            if (preg_match('/不需要|不用|无需|不要/u', $said) === 1) {
                continue;
            }
            foreach (self::rolesIn($said) as $role) {
                $out[] = ['role' => $role, 'said' => $said];
            }
        }

        return $out;
    }

    /** @return list<string> 一个小句里点名的审批角色（按出现先后，去重） */
    public static function rolesIn(string $clause): array
    {
        // 复测 F18（原则 P1）：门槛语境（小句里有金额）里「看看 / 看一下 / 过一下」也当审批动词（弱动词，只认管理类角色）
        $verbRe = self::hasAmount($clause) || self::sized($clause) ? '/(?:'.self::VERB.'|'.self::LOOK.'|'.self::TIER_VERB.')/u' : '/(?:'.self::VERB.')/u';
        $out = [];
        // 复测 F19（HK19 · G-A3）：「大额的找老板」「超出店长权限的找老板」「找老板签字」——人在动词后面
        foreach (self::askedRoles($clause) as $r) {
            if (! in_array($r, $out, true)) {
                $out[] = $r;
            }
        }
        if (preg_match_all($verbRe, $clause, $verbs, PREG_OFFSET_CAPTURE) === 0) {
            return $out;
        }
        foreach ($verbs[0] as [$verb, $byteAt]) {
            $weak = preg_match(self::WEAK_VERB, (string) $verb) === 1;
            $before = substr($clause, 0, (int) $byteAt);
            // 动词前面最多 20 个字：「服务费超过3000元的订单要门店店长」
            $window = mb_substr($before, max(0, mb_strlen($before) - 20));
            // 「来 / 先 / 再 / 亲自」这类夹在角色和动词之间的虚词先去掉
            // 「加一步「质量经理」审批」：角色名后面的引号先去掉
            $window = (string) preg_replace('/[」』”"]+\s*$/u', '', $window);
            // 复测 F12（HK12）：「采购经理、财务总监和总经理依次审批」丢了最后一个——「依次 / 逐级 / 分别…」也是夹在中间的虚词
            $window = (string) preg_replace('/(?:依次|逐级|逐一|分别|先后|按顺序|顺序|一起|共同|联合|会同|都)$/u', '', $window);
            $window = (string) preg_replace('/(?:来|先|再|亲自|统一|一起|共同|负责|进行|做|去)$/u', '', $window);
            // 复测 F19（HK19 · G-A3）：「店长自己批」「仍由店长一人审批」「店长单独签」
            $window = (string) preg_replace('/(?:自己|自个儿|一人|一个人|单独|独自|本人)(?:来|先|再)?$/u', '', $window);
            foreach (preg_split('/和|与|及|以及|或者|或|跟|、|\/|＋|\+/u', $window) ?: [] as $piece) {
                $role = self::roleOf(trim($piece));
                if ($role !== null && $weak && preg_match(self::MANAGER, $role) !== 1) {
                    continue;
                }
                if ($role !== null && ! in_array($role, $out, true)) {
                    $out[] = $role;
                }
            }
        }

        return $out;
    }

    /** 复测 F15（HK15 · S-A1）：一个词本身像不像审批角色（「运营总监」「车队长」；「车辆维修单」「5000元」不是） */
    public static function isRole(string $word): bool
    {
        $word = trim($word);
        if (mb_strlen($word) < 2 || mb_strlen($word) > 8 || preg_match('/[0-9A-Za-z]/u', $word) === 1) {
            return false;
        }

        return preg_match('/(?:'.self::SUFFIX.')$/u', $word) === 1 && preg_match(self::NOT_ROLE, $word) !== 1;
    }

    /**
     * 复测 F16（HK16 · B-G3）：审批语境里的「签字就行 / 签个字 / 签一下」指的是审批（批了就行），不是手写签名。
     * 认法：小句里有点名的审批角色（管理类：护士长 / 店长 / 经理…），签字说法后面是「就行 / 即可 / 就可以 / 同意 / 放行」，
     * 或者说法本身是「签个字 / 签一下」，或者同一小句带金额档位（「两千以下护士长签字」）。
     * 说了「手写 / 亲笔 / 手签 / 电子签 / 签名」的，或者打印出来纸上签的，仍是签名。
     */
    public static function approvalSign(string $clause): bool
    {
        if (preg_match('/签字|签个字|签下字|签一下/u', $clause) !== 1 || preg_match('/手写|亲笔|手签|电子签|签名|签字栏|签字页|打印|纸质|纸上|打出来/u', $clause) === 1) {
            return false;
        }
        if (self::rolesIn($clause) === []) {
            return false;
        }

        return preg_match('/签个字|签下字|签一下|签字(?:就行|即可|就可以|就好|就够|同意|批准|放行|通过|就算|了?就能)/u', $clause) === 1
            || self::tier($clause) !== null
            // 复测 F19（HK19 · G-A3）：「大额的找老板签字」是找他批，不是手写签名
            || self::askedRoles($clause) !== [];
    }

    private static function roleOf(string $piece): ?string
    {
        if ($piece === '') {
            return null;
        }
        $piece = self::upper($piece);
        // 最后一个边界词之后（贪婪匹配到最后一个），剩下的要以职务后缀结尾
        $role = (string) preg_replace('/^.*(?:'.self::BOUNDARY.')/u', '', $piece);
        $role = trim((string) preg_replace('/^[0-9.]+/u', '', $role));
        // 复测 F19（HK19 · G-A1）：「超过两千老板批」「一万以上院长」——门槛数紧贴着人名，数（和单位）不是人名的一部分
        // 复测 F20（HK20 · B-S1）：「不到五位数店长」「没到四位数前台主管」——比较词 + X 位数 不是人名的一部分
        $role = trim((string) preg_replace('/^(?:不超过|没超过|超过|超出|不到|没到|没有到|未到|不足|不满|低于|高于|过了|上了|过|超|上|满)?[0-9一二两三四五六七八九十]{1,2}\s*位数(?:及以上|以上|以下|以内|之内)?(?:的)?/u', '', $role));
        // 复测 F23（HK23 · B-G2）：「没上五百车队长」「不过五百车队长」——比较词（含否定）+ 数 不是人名的一部分（前面还连着主语的也去掉）
        // 复测 F24（HK24 · H24-S5）：「够上一千了厨房总监」「满了一千的厨房总监」——「够上 / 满了」和门槛后的「了」都不是人名的一部分
        $role = trim((string) preg_replace('/^.*?(?:没有|还没|没|未|不)?(?:超过|超出|超了|超|过了|过|上了|上|到了|够上了|够上|够了|满了|满|达到了|达到|低于|高于|不足|不到)[0-9.一二两三四五六七八九十百千万亿]+(?:多|来)?(?:块钱|块|元|万元|万)?(?:了|的)?(?=[\x{4e00}-\x{9fa5}]{2})/u', '', $role));
        $role = trim((string) preg_replace('/^(?:(?:没有|还没|没|未|不)?(?:超过|超出|超了|超|过了|过|上了|上|到了|到|够上了|够上|够了|够|满了|满|达到了|达到|低于|高于|不足|不到))?[0-9.一二两三四五六七八九十百千万亿]+(?:多|来)?(?:块钱|块|元|万元|万)?(?:了|的)?/u', '', $role));
        // 复测 F21（HK21 · B-G1）：「一千起厨房总监」「一千块以上（含）厨房总监」——门槛的尾巴（起 / （含） / 及以上…）不是人名的一部分
        $role = self::stripTierTail($role);
        if (mb_strlen($role) < 2 || mb_strlen($role) > 8) {
            return null;
        }
        if (preg_match('/(?:'.self::SUFFIX.')$/u', $role) !== 1 || preg_match(self::NOT_ROLE, $role) === 1) {
            return null;
        }
        if (preg_match('/[0-9A-Za-z]/u', $role) === 1) {
            return null;
        }
        // 复测 F19（HK19 · G-A3）：「几千块的小单子前台主管」→ 前台主管
        $bare = (string) preg_replace('/^(?:'.self::MODIFIER.')/u', '', $role);
        if ($bare !== $role && mb_strlen($bare) >= 2 && preg_match('/(?:'.self::SUFFIX.')$/u', $bare) === 1 && preg_match(self::NOT_ROLE, $bare) !== 1) {
            return $bare;
        }

        return $role;
    }

    /** 复测 F21（HK21 · B-G1）：人名前面残留的门槛尾巴：起 / （含）/（不含）/ 及以上 / 以上 / 以下 / 以内 / 往上 / 开外…，可叠着出现 */
    public static function stripTierTail(string $role): string
    {
        for ($i = 0; $i < 3; $i++) {
            $next = trim((string) preg_replace('/^(?:[（(]\s*(?:含|包含|含本数|含本级|不含|不包含)[^）)]{0,8}[)）]|其余的?|其他的?|其它的?|剩下的?|剩余的?|整|封顶|及以上|及以下|以上|以下|以内|之内|往上|往下|朝上|开外|起(?![重草吊点始动步])(?=[\x{4e00}-\x{9fa5}]{2})|的)/u', '', $role));
            if ($next === $role) {
                break;
            }
            $role = $next;
        }

        return $role;
    }

    /**
     * 档位：比较词 + 数 + 单位。超过 / 高于 / 大于 → gt；满 / 达到 / 以上 / 不低于 → gte；低于 / 小于 / 不足 → lt；不超过 / 以下 / 以内 → lte。
     *
     * @return array{op: string, number: float, unit: string, subject: string}|null
     */
    public static function tier(string $clause): ?array
    {
        // 复测 F19（HK19 · S-A1）：「超过五位数」= 超过 10000，「上了四位数」= 超过 1000
        // 复测 F23（HK23 · B-G1）：大写数字（伍佰、壹仟、贰万）先换成小写
        // 「上了五位数」说的是到了五位数（≥ 10000），边界不按字面的「超过」核（exact 不认）
        $digits = str_contains($clause, '位数');
        $clause = self::digitsWord(self::upper($clause));
        // 复测 F14（HK14 · B3）：「3千克」的「千」是单位的一部分，不是三千
        $num = '([0-9]+(?:\.[0-9]+)?\s*(?:[万千](?!克|米|瓦))?|[一二两三四五六七八九十百千万]+(?<!千)(?=千克)|[一二两三四五六七八九十百千万]+)';
        // 复测 F14（HK14 · B3）：「500克以内」——重量、容量、时间单位也要认（以前「克」认不出，档位为空，判成做到）
        $unit = '(万元|千元|块钱|元|块|千克|公斤|kg|克|g|吨|斤|毫升|ml|mL|升|L|个小时|小时|分钟|天|日|周|个月|月|年|件|个|台|套|次|单|人|箱|批|瓶|包|米|公里|km)?';
        $map = [
            // 复测 F21（HK21 · S1）：「未达一千元」「没达到一千」「不达一千」= 低于（先认，免得「达到」被当成 ≥）
            // 复测 F22（HK22 · S5）：「没够一千 / 不够两千 / 达不到一千 / 够不上一千」= 低于（先认，免得「够」被当成 ≥）
            // 复测 F24（HK24 · H24-S5）：「没够上一千 / 没有够上 / 还没满一千」= 低于
            ['/(未达到|没有达到|没达到|未能达到|未达|没达|不达|达不到|够不上|够不到|没够到|没有够上|没够上|不够上|没有够|没够|不够)\s*'.$num.'\s*'.$unit.'/u', 'lt'],
            // 复测 F22（HK22 · S5）：「小于等于 / 大于等于」先认（免得被「小于 / 大于」先认走、丢了等号）
            ['/(小于等于|小于或等于|少于等于|低于等于|不大于等于)\s*'.$num.'\s*'.$unit.'/u', 'lte'],
            ['/(大于等于|大于或等于|多于等于|高于等于|不小于等于)\s*'.$num.'\s*'.$unit.'/u', 'gte'],
            // 复测 F12（HK12）：「不超过两千元」被「超过」先认走、方向反了。带「不」的先认，单字比较词前面不能是「不」
            ['/(不超过|不高于|不大于|不多于|没超过|没有超过|未超过|没过|≤|<=)\s*'.$num.'\s*'.$unit.'/u', 'lte'],
            // 复测 F23（HK23 · H23-S2 / B-S1 / B-G4）：否定词 + 超 / 过 / 上 / 破 = 方向反过来（「没超五百」「不超五百」「不过五百」「没上五百」= ≤ 500），
            // 必须先于「超 / 过」认，以前「没超五百」被读成「超五百」
            ['/((?:没有|还没有|还没|并没|并未|没|未|不)\s*(?:超过|超出|超了|超|过了|过|上了|上|破了|破|高于|大于|多于))\s*'.$num.'\s*'.$unit.'/u', 'lte'],
            // 复测 F23（HK23 · H23-S2）：「够了一千」「到了一千」「达到了一千」= 达到（前面有 不 / 没 / 未 的不算）
            // 复测 F24（HK24 · H24-S5）：「够上一千（了）/ 满了一千」也是达到
            ['/((?<![不未没能足])够上了|(?<![不未没能足])够上|(?<![不未没能足])够了|(?<![不未没])满了|(?<![不未没])到了|(?<![不未没])达到了)\s*'.$num.'\s*'.$unit.'/u', 'gte'],
            // 复测 F22（HK22 · S5）：「够一千的」= 达到（「不够 / 没够 / 能够 / 足够」不算）
            ['/(不低于|不少于|不小于|(?<![不未没])满|(?<![不未没])达到|(?<![不未没能足])够(?![不用了])|≥|>=)\s*'.$num.'\s*'.$unit.'/u', 'gte'],
            // 复测 F17（HK17 · G-A1）：「过一万 / 过了一万 / 上了一万 / 超了一万 / 破一万」也是超过
            ['/(?<!不)(超过|超出|高于|大于|多于|超了|过了|上了|破了|出了|超|(?<![经通路滤度错难])过(?!目|一眼|一下|个目)|破|>)\s*'.$num.'\s*'.$unit.'/u', 'gt'],
            // 复测 F20（HK20 · B-G2）：「没到四位数」「没有到一万」「未满五千」= 低于
            ['/(?<!不)(低于|小于|少于|不足|不到|没到|没有到|未到|不满|未满|没满|<)\s*'.$num.'\s*'.$unit.'/u', 'lt'],
        ];
        foreach ($map as [$re, $op]) {
            if (preg_match($re, $clause, $m, PREG_OFFSET_CAPTURE) === 1) {
                $n = self::number((string) $m[2][0]);
                if ($n === null) {
                    continue;
                }

                // 复测 F23（HK23 · G-8）：明说了比较词的档位，边界归哪边是确定的（exact），核对时正好等于门槛的单子也要对上
                return ['op' => $op, 'number' => $n, 'unit' => (string) ($m[3][0] ?? ''), 'subject' => self::subject(substr($clause, 0, (int) $m[0][1])), 'exact' => ! $digits];
            }
        }
        // 复测 F16（HK16 · S-B1）：「两千内」「五千起」也是档位（内 = 不超过，起 = 不低于）
        // 复测 F17（HK17 · G-A1 / B-G1）：「一万往上」「五千块往上」= 不低于；「一万开外」= 超过；「五千往下」= 不超过
        // 复测 F22（HK22 · S5）：「两千元整及以上」「到一万（含）以上」「五千封顶」「两千元以下（不含两千）」——
        // 整 / （含）/（不含 X）/ 封顶 都要认；（不含）把边界去掉（以下 → 小于，以上 → 大于），（含）明说带边界
        $incl = '(?:[（(]\s*(含|包含|含本数|不含|不包含)[^）)]{0,8}[)）])?';
        if (preg_match('/'.$num.'\s*'.$unit.'\s*(?:整)?\s*'.$incl.'\s*(及以上|以上|往上|朝上|起(?![来草码点])|开外|及以下|以下|往下|以内|之内|内|封顶|为上限|以下封顶)\s*'.$incl.'/u', $clause, $m, PREG_OFFSET_CAPTURE) === 1) {
            $n = self::number((string) $m[1][0]);
            if ($n !== null) {
                $dir = (string) $m[4][0];
                $mark = (string) (($m[3][0] ?? '') !== '' ? $m[3][0] : ($m[5][0] ?? ''));
                $up = in_array($dir, ['及以上', '以上', '往上', '朝上', '起'], true);
                $op = $up ? 'gte' : ($dir === '开外' ? 'gt' : 'lte');
                if (str_starts_with($mark, '不')) {
                    $op = $up ? 'gt' : ($dir === '开外' ? 'gt' : 'lt');
                }

                return ['op' => $op, 'number' => $n, 'unit' => (string) ($m[2][0] ?? ''), 'subject' => self::subject(substr($clause, 0, (int) $m[0][1])),
                    'loose' => $mark === '' && in_array($dir, ['以上', '往上', '朝上', '起'], true), 'edge' => $mark === '' && ! in_array($dir, ['及以上', '及以下', '开外'], true),
                    'exact' => ! $digits && ($mark !== '' || in_array($dir, ['及以上', '及以下'], true))];
            }
        }
        // 复测 F17（HK17 · G-A1）：「过万 / 破万 / 超万 / 上万」「过千」——没有数字，单位本身就是数
        if (preg_match('/(?<![经通路滤度错难不])(过|破|超|上)([万千])(?![0-9一二两三四五六七八九十])\s*(元|块钱|块)?/u', $clause, $m, PREG_OFFSET_CAPTURE) === 1) {
            return ['op' => $m[1][0] === '上' ? 'gte' : 'gt', 'number' => $m[2][0] === '万' ? 10000.0 : 1000.0, 'unit' => (string) ($m[3][0] ?? ''), 'subject' => self::subject(substr($clause, 0, (int) $m[0][1])), 'loose' => $m[1][0] === '上'];
        }

        return null;
    }

    /** 比较词前面说的是哪一项（「服务费」「领用金额」「采购」）：去掉「的 / 订单 / 单子」这类尾巴 */
    private static function subject(string $before): string
    {
        // 复测 F23（HK23）：「还没到 / 并没超过」里的「还 / 并」不是主语的一部分
        $s = (string) preg_replace('/(?:还|并|也|都|就|一单|单子)$/u', '', trim($before));
        $s = (string) preg_replace('/(?:金额|总额|总价|费用)?(?:的)?$/u', '', $s);
        if (preg_match('/([\x{4e00}-\x{9fa5}A-Za-z]{1,8})$/u', $s, $m) !== 1) {
            return '';
        }
        $s = (string) preg_replace('/^.*(?:如果|若|凡是|只要|当|要是|的|，|,)/u', '', $m[1]);

        return mb_strlen($s) >= 2 ? $s : '';
    }

    /** 「3000」「1万」「2.5万」「五千」「三千块」→ 数 */
    public static function number(string $raw): ?float
    {
        $raw = trim(self::upper($raw));
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^([0-9]+(?:\.[0-9]+)?)\s*([万千]?)$/u', $raw, $m) === 1) {
            return (float) $m[1] * ($m[2] === '万' ? 10000 : ($m[2] === '千' ? 1000 : 1));
        }
        $digits = ['零' => 0, '一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];
        $units = ['十' => 10, '百' => 100, '千' => 1000];
        $total = 0;
        $section = 0;
        $cur = 0;
        // 复测 F16：口语省掉末位单位「一万五」= 15000、「两千五」= 2500（中间有「零」的「一万零五」不算）
        $last = 0;
        $zero = false;
        foreach (preg_split('//u', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            if (isset($digits[$ch])) {
                $cur = $digits[$ch];
                $zero = $zero || $ch === '零';
            } elseif (isset($units[$ch])) {
                $section += ($cur === 0 ? 1 : $cur) * $units[$ch];
                $cur = 0;
                $last = $units[$ch];
                $zero = false;
            } elseif ($ch === '万') {
                $total += ($section + $cur) * 10000;
                $section = 0;
                $cur = 0;
                $last = 10000;
                $zero = false;
            } else {
                return null;
            }
        }
        if ($cur > 0 && $last >= 100 && ! $zero) {
            $cur *= intdiv($last, 10);
        }
        $v = $total + $section + $cur;

        return $v > 0 ? (float) $v : null;
    }

    /** 复测 F23（HK23 · B-G1）：大写数字换成小写（伍佰 → 五百、壹仟 → 一千、贰万 → 二万） */
    public static function upper(string $s): string
    {
        return strtr($s, ['零' => '零', '〇' => '零', '壹' => '一', '贰' => '二', '貳' => '二', '叁' => '三', '參' => '三', '肆' => '四', '伍' => '五', '陆' => '六', '陸' => '六',
            '柒' => '七', '捌' => '八', '玖' => '九', '拾' => '十', '佰' => '百', '仟' => '千', '萬' => '万']);
    }

    /**
     * 按句号切句，句内按逗号切段；没有审批动词的那一段接到后面紧挨着的一段上
     * （「服务费超过3000元的订单，要门店店长审批」是一条）。
     *
     * @return list<string>
     */
    public static function clauses(string $text): array
    {
        return array_merge([], ...self::sentences($text));
    }

    /** @return list<list<string>> 按句分组的小句（后半句承接前半句时只在同一句里承接） */
    private static function sentences(string $text): array
    {
        $all = [];
        foreach (preg_split('/[。；;！!？?\n]+/u', $text) ?: [] as $sentence) {
            $out = [];
            $carry = '';
            foreach (preg_split('/[，,]/u', $sentence) ?: [] as $seg) {
                $seg = trim($seg);
                if ($seg === '') {
                    continue;
                }
                if (! self::approvalClause($seg)) {
                    $carry = $seg;

                    continue;
                }
                $out[] = $carry !== '' ? $carry.'，'.$seg : $seg;
                $carry = '';
            }
            if ($out !== []) {
                $all[] = $out;
            }
        }

        return $all;
    }

    // ---------- 核对 ----------

    /**
     * 拿蓝本核一条要求。
     *
     * @param  array{roles: list<string>, op: ?string, number: ?float, unit: string, subject: string, said: string}  $wish
     * @param  list<string>  $formKeys  只在这几张单据的审批里找（空 = 全部；按话里的单据名 / 金额项能认出就收窄）
     * @return array{status: string, why: string, form: ?string}
     */
    public static function check(Blueprint $bp, array $wish, array $formKeys = [], bool $strictApprover = false, bool $exclusive = false): array
    {
        $flows = array_values(array_filter($bp->approvalFlows(), 'is_array'));
        // 复测 F15（HK15 · S-B1）：整套系统一条审批都没有、单据已经建了——点名的审批要求确定没做到（锚定在「没有审批」这件事上），
        // 不再因为认不出是哪张单据就判「认不准」、悄悄不提
        if ($flows === [] && $formKeys === [] && $bp->formColumns() !== []) {
            return ['status' => 'unmet', 'why' => '这套系统里还没有审批流程', 'form' => null];
        }
        $form = $formKeys === [] ? self::formFor($bp, $flows, $wish) : null;
        // 复测 F22（HK22 · S1）：主语点了单据、却有几张名字一样接近——认不准是哪张，问客户（不拿别的单上的分档顶）
        if ($formKeys === [] && $form === null && self::namedIn($bp, $flows, $wish) === null) {
            $sf = self::subjectForm($bp, (string) ($wish['subject'] ?? ''));
            if ($sf['ambiguous']) {
                return ['status' => 'unsure', 'why' => '「'.(string) $wish['subject'].'」可能是「'.implode('」也可能是「', array_slice($sf['names'], 0, 3)).'」，认不准说的是哪张单据', 'form' => null, 'ask_form' => $sf['names']];
            }
        }
        // 复测 F17（HK17 · G-A1）：点了人、话里有金额，门槛却没认出来——这种时候按任何流程都不能判满足（假完成风险），一律认不准，由回复照实问客户
        if (($wish['tier_unsure'] ?? false) === true) {
            return ['status' => 'unsure', 'why' => '「'.mb_substr((string) $wish['said'], 0, 30).'」里的金额门槛没认准（只认出了「'.implode('」「', (array) $wish['roles']).'」），不能算按金额分好档了', 'form' => $form ?? ($formKeys[0] ?? null), 'tier_unsure' => true];
        }
        // 复测 F13（HK13 阻塞①）：带档位的要求认不出单据时，不能在全系统任意一张单据上找到同名角色就算 ok——
        // 只有一张单据按这个金额分档时，就锚定它；几张都分、或都没分，认不准
        if ($formKeys === [] && $form === null && ($wish['number'] ?? null) !== null) {
            $form = self::tieredForm($flows, (float) $wish['number']);
            if ($form === null && $wish['roles'] !== []) {
                return ['status' => 'unsure', 'why' => '认不出说的是哪张单据的审批', 'form' => null];
            }
        }
        $anchored = $formKeys !== [] || ($form !== null && (self::namedIn($bp, $flows, $wish) === $form || self::subjectForm($bp, (string) ($wish['subject'] ?? ''))['key'] === $form
            || (($wish['number'] ?? null) !== null && self::tieredForm($flows, (float) $wish['number']) === $form)));
        $scope = $formKeys !== [] ? $formKeys : ($form !== null ? [$form] : []);
        $inScope = array_values(array_filter($flows, static fn (array $f): bool => $scope === [] || in_array((string) ($f['__columnKey'] ?? $f['form_key'] ?? ''), $scope, true)));

        if ($flows === [] || $inScope === []) {
            // 整套系统一条审批都没有（或认出的那张单据没有审批）：确定没做到；还没生成到审批（没有表单）时认不准
            if ($bp->formColumns() === []) {
                return ['status' => 'unsure', 'why' => '还没有单据', 'form' => $form];
            }
            $where = $form !== null ? '「'.self::formName($bp, $form).'」' : '';

            return ['status' => 'unmet', 'why' => $where.'没有审批流程', 'form' => $form];
        }

        $loose = false;
        $whys = [];
        $byName = [];
        foreach ($wish['roles'] as $role) {
            $hit = self::roleHit($bp, $inScope, $role);
            // 复测 F12（HK12）：节点叫「财务主管审批」，审批人却是「提交人的第 2 级上级」——只有名字对上，审批人不是这个角色
            if ($hit === 'name_only') {
                $byName[] = self::nameOnlyWhy($bp, $inScope, $role);
                $loose = true;

                continue;
            }
            if ($hit === 'none') {
                // 认出的单据上没有，别的单据的审批里有：单据是按名字 / 金额档位锚定的，就是这张没有（不拿别的单据的同名角色充数）；
                // 单据是猜的，认不准是哪张，不判没做到
                if ($scope !== [] && ! $anchored && self::roleHit($bp, $flows, $role) !== 'none') {
                    $loose = true;

                    continue;
                }
                if ($scope === []) {
                    // 认不出单据，全系统都没有这个角色：确实没有
                    $whys[] = '审批里没有「'.$role.'」这一步';

                    continue;
                }

                $whys[] = ($form !== null ? '「'.self::formName($bp, $form).'」的' : '').'审批里没有「'.$role.'」这一步';

                continue;
            }
            $loose = $loose || $hit === 'loose';
            // 带档位：这个角色要落在对应的那一档（或不分档的主线）上；只在另一档里出现 = 没做到
            if (($wish['number'] ?? null) !== null && $hit === 'full') {
                $side = self::roleSide($bp, $inScope, $role, (float) $wish['number'], (string) $wish['op']);
                if ($side === 'other') {
                    $whys[] = '「'.$role.'」只在'.self::sideText((string) $wish['op'], true).self::fmt((float) $wish['number']).'的那一档，'
                        .self::sideText((string) $wish['op']).self::fmt((float) $wish['number']).(string) $wish['unit'].'的单子走不到'.$role;
                } elseif ($side === 'unknown') {
                    $loose = true;
                }
            }
        }

        if (($wish['number'] ?? null) !== null) {
            $rules = [];
            foreach ($inScope as $f) {
                array_push($rules, ...self::rules(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []));
            }
            $numeric = array_values(array_filter($rules, static fn (array $r): bool => is_numeric($r['value'] ?? null)));
            $hit = array_filter($numeric, static fn (array $r): bool => abs((float) $r['value'] - (float) $wish['number']) < 0.0001 && self::sameSide((string) ($r['operator'] ?? ''), (string) $wish['op']));
            // 复测 F19（HK19 · S-A6）：「≤ 2000」一支 +「其它情况」兜底一支——兜底那支就是「超过 2000」这一档，不能说没有这一档
            $comp = $hit === [] ? self::complementDefault($inScope, (float) $wish['number'], (string) $wish['op']) : null;
            if ($comp !== null) {
                $hit = [true];
                if ($whys !== []) {
                    // 人不在那一支里：说清楚这一档走的是兜底那一支、现在是什么样
                    $whys[] = self::sideText((string) $wish['op']).self::fmt((float) $wish['number']).(string) $wish['unit'].'的单子走「其它情况」那一支'.($comp === 'empty' ? '，现在那一支是空的（没人审就直接通过）' : '');
                }
            }
            if ($hit === []) {
                $n = self::fmt((float) $wish['number']).(string) $wish['unit'];
                if ($numeric === []) {
                    $whys[] = '审批没有按「'.$n.'」分档（现在不分金额都走同一条路）';
                } else {
                    $have = array_values(array_unique(array_map(static fn (array $r): string => self::fmt((float) $r['value']), $numeric)));
                    // 复测 F15（HK15 · G-A4）：「审批按 5000 分档，没有「5000元」这一档」自相矛盾——同一个数上分了档、只是方向不对时照实说是哪一档
                    $same = array_values(array_unique(array_map(static fn (array $r): string => self::opSymbol((string) ($r['operator'] ?? '')).' '.self::fmt((float) $r['value']),
                        array_filter($numeric, static fn (array $r): bool => abs((float) $r['value'] - (float) $wish['number']) < 0.0001))));
                    $whys[] = $same !== []
                        ? '审批在 '.self::fmt((float) $wish['number']).' 上只分了「'.implode('」「', $same).'」，没有「'.self::opWord((string) $wish['op']).' '.$n.'」这一档'
                        : '审批按 '.implode(' / ', $have).' 分档，没有「'.$n.'」这一档';
                }
            }
        }

        // 复测 F23（HK23 · G-8）：「小于等于一千」明说了含边界，审批却按「< 1000」分——正好 1000 的单子去了另一档，要报
        // 只在最后核对时查（建系统补档时不查），只认明说了比较词的档位（「一千以上 / 以下」这类本来就说不清边界的不查）
        if ($exclusive && ($wish['exact'] ?? false) === true && ($wish['number'] ?? null) !== null && $whys === [] && ! self::overlaps($inScope, (float) $wish['number'])) {
            $edge = self::edgeOff($inScope, (float) $wish['number'], (string) $wish['op']);
            if ($edge !== null) {
                $n = self::fmt((float) $wish['number']);
                $whys[] = '正好 '.$n.(string) $wish['unit'].' 的单子：您说的是「'.self::opWord((string) $wish['op']).' '.$n.'」归这一档'
                    .(in_array((string) $wish['op'], ['lte', 'gte'], true) ? '（含 '.$n.'）' : '（不含 '.$n.'）').'，现在审批按「'.$edge.'」分，'.$n.' 走的是另一档';
            }
        }
        // 复测 F17（HK17 · G-A1）：「一万以内护理组长审核就行」——这一档只要他一个人；这一档的路上还有别的审批步骤（一万以内也要站长批）= 没做到
        // 只在最后核对（回复 / 匹配表 / 方案核对）时查；建系统补档时不查（多出来的骨架步骤由 trimExtra / dedupeRoles 去掉）
        if ($exclusive && ($wish['number'] ?? null) !== null && $whys === [] && $wish['roles'] !== [] && preg_match('/就行|就可以|即可|就够|就好|就成|就完事|就算过/u', (string) $wish['said']) === 1) {
            $extra = [];
            foreach ($inScope as $f) {
                $labels = self::fieldLabels($bp, (string) ($f['__columnKey'] ?? ''));
                self::extraOnSide(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : [], [], (array) $wish['roles'], $labels, (float) $wish['number'], (string) $wish['op'], $extra);
            }
            $extra = array_values(array_unique($extra));
            if ($extra !== []) {
                $whys[] = self::sideText((string) $wish['op']).self::fmt((float) $wish['number']).((string) $wish['unit'] !== '' ? (string) $wish['unit'] : ' ').'的单子除了「'.implode('」「', (array) $wish['roles']).'」，还要过「'.implode('」「', $extra).'」，和「'.mb_substr((string) $wish['said'], 0, 30).'」不一样';
            }
        }

        if ($whys !== []) {
            return ['status' => 'unmet', 'why' => implode('；', [...$whys, ...$byName]), 'form' => $form];
        }
        // 复测 F18（HK18 · S-A1，原则 P1 后半）：审批人在流程里有，不等于做到了——这句没说金额，审批却按金额分了档、这个人只在其中一档：
        // 证明不了「这句说的单子都走到他」，认不准（不判满足）
        if (($wish['number'] ?? null) === null && $wish['roles'] !== [] && $inScope !== []) {
            $partial = [];
            foreach ($inScope as $f) {
                $nodes = is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : [];
                $numeric = array_filter(self::rules($nodes), static fn (array $r): bool => is_numeric($r['value'] ?? null));
                if ($numeric === []) {
                    continue;
                }
                $labels = self::fieldLabels($bp, (string) ($f['__columnKey'] ?? ''));
                foreach ($wish['roles'] as $role) {
                    if (self::roleHit($bp, [$f], (string) $role) !== 'none' && ! self::everyPath($nodes, (string) $role, $labels)) {
                        $partial[] = (string) $role;
                    }
                }
            }
            if ($partial !== []) {
                return ['status' => 'unsure', 'why' => '审批按金额分了档，「'.implode('」「', array_unique($partial)).'」只在其中一档里，「'.mb_substr((string) $wish['said'], 0, 30).'」没说哪些金额要'.implode('、', array_unique($partial)).'审，不能算做到了', 'form' => $form, 'tier_partial' => true];
            }
        }
        // 档位边界重叠（≤2000 和 ≥2000 两个分支，正好 2000 两边都走）：说得出具体问题，但不冤枉成没做到
        if (($wish['number'] ?? null) !== null && $byName === [] && self::overlaps($inScope, (float) $wish['number'])) {
            return ['status' => 'unsure', 'why' => '正好 '.self::fmt((float) $wish['number']).(string) $wish['unit'].' 的单子两个分支都会走', 'form' => $form];
        }
        if ($byName !== []) {
            // 修改时核对（strict）：照实说是谁在审、怎么改；建系统时的总核对只记认不准（不冤枉，也不让 NamedApprovals 再插一步同名节点）
            return ['status' => $strictApprover ? 'unmet' : 'unsure', 'why' => implode('；', $byName), 'form' => $form];
        }

        return $loose ? ['status' => 'unsure', 'why' => '角色名只对上了一部分', 'form' => $form] : ['status' => 'ok', 'why' => '', 'form' => $form];
    }

    /** 话里（含承接的前半句）点了单据名，且只对上一张：那张的 key */
    private static function namedIn(Blueprint $bp, array $flows, array $wish): ?string
    {
        $said = (string) $wish['said'].'|'.(string) ($wish['context'] ?? '');
        $hits = [];
        foreach ($flows as $f) {
            $key = (string) ($f['__columnKey'] ?? '');
            $name = (string) ($f['form_name'] ?? ($bp->findColumn($key)['name'] ?? ''));
            $stem = (string) preg_replace('/(单据|单|表|记录|申请)$/u', '', $name);
            foreach (array_unique([$name, $stem, ...(preg_split('/与|和|及/u', $stem) ?: [])]) as $v) {
                if (mb_strlen($v) >= 2 && str_contains($said, $v)) {
                    $hits[$key] = true;
                    break;
                }
            }
        }

        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }

    /** 只有一张单据的审批按这个数分档：那张的 key */
    private static function tieredForm(array $flows, float $number): ?string
    {
        $hits = [];
        foreach ($flows as $f) {
            foreach (self::rules(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $r) {
                if (is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $number) < 0.0001) {
                    $hits[(string) ($f['__columnKey'] ?? '')] = true;
                }
            }
        }

        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }

    /**
     * 角色落在哪一档：on = 不分档的主线上、或对应档位的分支里；other = 只在相反那一档；unknown = 分支条件认不出。
     */
    private static function roleSide(Blueprint $bp, array $flows, string $role, float $number, string $op): string
    {
        $seen = [];
        foreach ($flows as $f) {
            $labels = self::fieldLabels($bp, (string) ($f['__columnKey'] ?? ''));
            self::walkSides(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : [], [], $role, $labels, $number, $op, $seen);
        }
        if (in_array('on', $seen, true)) {
            return 'on';
        }
        if (in_array('unknown', $seen, true) || $seen === []) {
            return 'unknown';
        }

        return 'other';
    }

    /** @param list<string> $path 一路上经过的分支在这一档上的判断（on / other / unknown / none） */
    private static function walkSides(array $nodes, array $path, string $role, array $labels, float $number, string $op, array &$seen): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['type'] ?? '') === 'approval' || isset($node['approver'])) {
                $a = is_array($node['approver'] ?? null) ? $node['approver'] : [];
                $id = (string) ($a['memberFieldId'] ?? $a['memberFieldCode'] ?? '');
                $text = (string) ($node['name'] ?? '').'|'.(string) ($a['memberFieldLabel'] ?? '').'|'.($id !== '' ? (string) ($labels[$id] ?? '') : '');
                if (str_contains($text, $role)) {
                    $seen[] = in_array('other', $path, true) ? 'other' : (in_array('unknown', $path, true) ? 'unknown' : 'on');
                }
            }
            $branches = array_values(array_filter((array) ($node['branches'] ?? []), 'is_array'));
            foreach ($branches as $b) {
                $here = self::branchSide($b, $branches, $number, $op);
                self::walkSides((array) ($b['children'] ?? []), [...$path, $here], $role, $labels, $number, $op, $seen);
            }
        }
    }

    /** 复测 F18（原则 P1）：每一条路径都会经过这个角色的审批步骤（主线上有，或者某个条件的每一个分支里都有） */
    private static function everyPath(array $nodes, string $role, array $labels): bool
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['type'] ?? '') === 'approval' || isset($node['approver'])) {
                $a = is_array($node['approver'] ?? null) ? $node['approver'] : [];
                $id = (string) ($a['memberFieldId'] ?? $a['memberFieldCode'] ?? '');
                $text = (string) ($node['name'] ?? '').'|'.(string) ($a['memberFieldLabel'] ?? '').'|'.($id !== '' ? (string) ($labels[$id] ?? '') : '');
                if (str_contains($text, $role) || (($core = self::core($role)) !== '' && str_contains($text, $core))) {
                    return true;
                }
            }
            $branches = array_values(array_filter((array) ($node['branches'] ?? []), 'is_array'));
            if ($branches !== []) {
                $all = true;
                foreach ($branches as $b) {
                    if (! self::everyPath((array) ($b['children'] ?? []), $role, $labels)) {
                        $all = false;
                        break;
                    }
                }
                if ($all) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * 复测 F17：这一档一定会经过的审批步骤里，不是点名那几个人的（只算路上每个分支都确定是这一档的；认不出的不算，不冤枉）。
     *
     * @param  list<string>  $out
     */
    private static function extraOnSide(array $nodes, array $path, array $roles, array $labels, float $number, string $op, array &$out): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if ((($node['type'] ?? '') === 'approval' || isset($node['approver'])) && array_diff($path, ['on']) === []) {
                $a = is_array($node['approver'] ?? null) ? $node['approver'] : [];
                $id = (string) ($a['memberFieldId'] ?? $a['memberFieldCode'] ?? '');
                $text = (string) ($node['name'] ?? '').'|'.(string) ($a['memberFieldLabel'] ?? '').'|'.($id !== '' ? (string) ($labels[$id] ?? '') : '');
                $mine = false;
                foreach ($roles as $r) {
                    $mine = $mine || ((string) $r !== '' && str_contains($text, (string) $r));
                }
                if (! $mine && trim((string) ($node['name'] ?? '')) !== '' && ($a['mode'] ?? '') !== 'initiator') {
                    $out[] = (string) $node['name'];
                }
            }
            $branches = array_values(array_filter((array) ($node['branches'] ?? []), 'is_array'));
            foreach ($branches as $b) {
                self::extraOnSide((array) ($b['children'] ?? []), [...$path, self::branchSide($b, $branches, $number, $op)], $roles, $labels, $number, $op, $out);
            }
        }
    }

    /** 一条分支对「这一档」：on 命中、other 是相反一档、none 和这个数无关、unknown 认不出 */
    private static function branchSide(array $branch, array $siblings, float $number, string $op): string
    {
        $rules = array_values(array_filter((array) ($branch['condition']['rules'] ?? []), 'is_array'));
        if (! empty($branch['isDefault'])) {
            // 兜底分支：兄弟分支里有这个数的明确一档时，兜底就是另一边
            foreach ($siblings as $s) {
                if ($s === $branch) {
                    continue;
                }
                foreach ((array) ($s['condition']['rules'] ?? []) as $r) {
                    if (is_array($r) && is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $number) < 0.0001) {
                        return self::sameSide((string) ($r['operator'] ?? ''), $op) ? 'other' : 'on';
                    }
                }
            }

            return 'none';
        }
        foreach ($rules as $r) {
            if (is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $number) < 0.0001) {
                $ro = (string) ($r['operator'] ?? '');
                if (! in_array($ro, ['gt', 'gte', 'lt', 'lte', '>', '>=', '<', '<='], true)) {
                    return 'unknown';
                }

                return self::sameSide($ro, $op) ? 'on' : 'other';
            }
        }

        return $rules === [] ? 'none' : 'unknown';
    }

    /**
     * 复测 F19：某个条件节点在这个数上只分了正好相反的一档（要的是 > N，分的是 ≤ N），同一个节点还有「其它情况」兜底分支——兜底就是要的这一档。
     * 返回 'empty'（兜底那支是空的）/ 'filled' / null（不是这种情况）。
     */
    private static function complementDefault(array $flows, float $number, string $op): ?string
    {
        $opposite = ['gt' => ['lte', '<='], 'gte' => ['lt', '<'], 'lt' => ['gte', '>='], 'lte' => ['gt', '>']][$op] ?? [];
        $found = null;
        $walk = static function (array $nodes) use (&$walk, $number, $opposite, &$found): bool {
            foreach ($nodes as $n) {
                if (! is_array($n)) {
                    continue;
                }
                $branches = array_values(array_filter((array) ($n['branches'] ?? []), 'is_array'));
                $atNumber = false;
                $default = null;
                foreach ($branches as $b) {
                    if (! empty($b['isDefault'])) {
                        $default = (array) ($b['children'] ?? []) === [] ? 'empty' : 'filled';
                    }
                    foreach ((array) ($b['condition']['rules'] ?? []) as $r) {
                        $atNumber = $atNumber || (is_array($r) && is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $number) < 0.0001
                            && in_array((string) ($r['operator'] ?? ''), $opposite, true));
                    }
                    if ($walk((array) ($b['children'] ?? []))) {
                        return true;
                    }
                }
                if ($atNumber && $default !== null) {
                    $found = $default;

                    return true;
                }
            }

            return false;
        };
        foreach ($flows as $f) {
            if ($walk(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : [])) {
                return $found;
            }
        }

        return null;
    }

    /**
     * 复测 F23（HK23 · G-8）：审批在这个数上分的那一档，正好等于这个数的单子归哪边，和客户说的不一样时返回分档的写法（「< 1000」），一样返回 null。
     */
    private static function edgeOff(array $flows, float $number, string $op): ?string
    {
        $up = in_array($op, ['gt', 'gte'], true);
        $incl = in_array($op, ['gte', 'lte'], true);
        foreach ($flows as $f) {
            foreach (self::rules(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $r) {
                $ro = (string) ($r['operator'] ?? '');
                if (! is_numeric($r['value'] ?? null) || abs((float) $r['value'] - $number) >= 0.0001 || ! in_array($ro, ['gt', 'gte', 'lt', 'lte', '>', '>=', '<', '<='], true)) {
                    continue;
                }
                $rUp = in_array($ro, ['gt', 'gte', '>', '>='], true);
                $rIncl = in_array($ro, ['gte', 'lte', '>=', '<='], true);
                // 正好等于这个数的单子在配置里是不是落在客户说的这一边
                $toMine = $rUp === $up ? $rIncl : ! $rIncl;
                if ($toMine !== $incl) {
                    return self::opSymbol($ro).' '.self::fmt($number);
                }
            }
        }

        return null;
    }

    /** 同一个数上既有「≤」又有「≥」（两边都含等号）：正好这个数两个分支都走 */
    private static function overlaps(array $flows, float $number): bool
    {
        $ops = [];
        foreach ($flows as $f) {
            foreach (self::rules(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $r) {
                if (is_numeric($r['value'] ?? null) && abs((float) $r['value'] - $number) < 0.0001) {
                    $ops[(string) ($r['operator'] ?? '')] = true;
                }
            }
        }

        return (isset($ops['lte']) || isset($ops['<='])) && (isset($ops['gte']) || isset($ops['>=']));
    }

    /** 复测 F15（HK15 · G-A4）：档位的说法跟着比较方向走——不超过 = ≤、低于 = <、超过 = >、达到 = ≥（以前 ≤ 也写成「低于」） */
    public static function opWord(string $op): string
    {
        return match ($op) {
            'lt' => '低于',
            'lte' => '不超过',
            'gte' => '达到',
            default => '超过',
        };
    }

    private static function opSymbol(string $op): string
    {
        return ['lt' => '<', 'lte' => '≤', 'gt' => '>', 'gte' => '≥'][$op] ?? $op;
    }

    private static function sideText(string $op, bool $opposite = false): string
    {
        $up = in_array($op, ['gt', 'gte'], true);
        if ($opposite) {
            $up = ! $up;
        }

        return $up ? '超过 ' : '不超过 ';
    }

    /** 这条要求说的是哪张单据：话里点了单据名；没点名时按「服务费 / 领用金额」对单据上的数字项 */
    public static function formFor(Blueprint $bp, array $flows, array $wish): ?string
    {
        $said = (string) $wish['said'].'|'.(string) ($wish['context'] ?? '');
        $hits = [];
        foreach ($flows as $f) {
            $key = (string) ($f['__columnKey'] ?? '');
            $name = (string) ($f['form_name'] ?? ($bp->findColumn($key)['name'] ?? ''));
            $stem = (string) preg_replace('/(单据|单|表|记录|申请)$/u', '', $name);
            foreach (array_unique([$name, $stem, ...(preg_split('/与|和|及/u', $stem) ?: [])]) as $v) {
                if (mb_strlen($v) >= 2 && str_contains($said, $v)) {
                    $hits[$key] = true;
                    break;
                }
            }
        }
        if (count($hits) === 1) {
            return (string) array_key_first($hits);
        }
        $subject = (string) ($wish['subject'] ?? '');
        // 复测 F22（HK22 · S1，审批不可绕过）：主语就是单据名（「采购申请金额不足五千…」）——锚定名字里整个包含它的那张单
        // （门店采购申请单），在所有单据里找（那张单没有审批也算它，判没做到）；不再按「采购」两个字的金额项落到采购订单上
        if ($hits === []) {
            $named = self::subjectForm($bp, $subject);
            if ($named['key'] !== null) {
                return $named['key'];
            }
            if ($named['ambiguous']) {
                // 几张名字一样接近：只在这几张里按金额项认，认出一张才算
                $one = [];
                foreach ($flows as $f) {
                    $key = (string) ($f['__columnKey'] ?? '');
                    if (! in_array($key, $named['keys'], true)) {
                        continue;
                    }
                    foreach ($bp->fields($key) as $field) {
                        if (in_array((string) ($field['type'] ?? ''), ['number', 'money', 'formula'], true) && str_contains((string) ($field['label'] ?? ''), $subject)) {
                            $one[$key] = true;
                        }
                    }
                }

                return count($one) === 1 ? (string) array_key_first($one) : null;
            }
        }
        // 复测 F14（HK14 · B3）：「领用量在500克以内…」——主语「领用量」的前两个字只对上一张单据的名字（危化品领用申请）就是它
        // （按数字项对会同时对上「用剩退库登记」的「领用数量」）
        if ($hits === [] && mb_strlen($subject) >= 2) {
            $byName = [];
            foreach ($flows as $f) {
                $key = (string) ($f['__columnKey'] ?? '');
                if (str_contains((string) ($f['form_name'] ?? ($bp->findColumn($key)['name'] ?? '')), mb_substr($subject, 0, 2))) {
                    $byName[$key] = true;
                }
            }
            if (count($byName) === 1) {
                return (string) array_key_first($byName);
            }
        }
        if ($hits === [] && mb_strlen($subject) >= 2) {
            foreach ($flows as $f) {
                $key = (string) ($f['__columnKey'] ?? '');
                foreach ($bp->fields($key) as $field) {
                    if (in_array((string) ($field['type'] ?? ''), ['number', 'money', 'formula'], true) && str_contains((string) ($field['label'] ?? ''), mb_substr($subject, 0, 2))) {
                        $hits[$key] = true;
                    }
                }
            }
        }

        // 复测 F11 自测（会话 79）：话里只说「工单」、金额叫「服务费」，单据上没有同名项——系统里只有一条审批时就是它
        if ($hits === [] && count($flows) === 1) {
            return (string) ($flows[array_key_first($flows)]['__columnKey'] ?? '') ?: null;
        }

        return count($hits) === 1 ? (string) array_key_first($hits) : null;
    }

    /**
     * 复测 F22（HK22 · S1）：主语点的是哪张单据——名字里整个包含主语（去掉「金额 / 数量…」尾巴，至少两个字）的单据；
     * 几张都包含时取名字最接近的（多出来的字最少），并列就认不准（ambiguous）。只认表单，不认报表 / 看板。
     *
     * @return array{key: ?string, ambiguous: bool, names: list<string>, keys: list<string>}
     */
    public static function subjectForm(Blueprint $bp, string $subject): array
    {
        $subject = trim((string) preg_replace('/(?:的)?(?:金额|总金额|总额|总价|费用|数量|总数|合计)$/u', '', trim($subject)));
        if (mb_strlen($subject) < 2) {
            return ['key' => null, 'ambiguous' => false, 'names' => [], 'keys' => []];
        }
        $best = [];
        $min = PHP_INT_MAX;
        foreach ($bp->formColumns() as $c) {
            $name = trim((string) ($c['name'] ?? ''));
            $key = (string) ($c['key'] ?? '');
            if ($name === '' || $key === '' || ! str_contains($name, $subject)) {
                continue;
            }
            // 主语只有两个字（「维修」「报损」）时只认「主语 + 单 / 申请单 / 记录…」这样的单名；「维修」不算点了「维修验收单」
            // （「维修费用不超过三千」说的是报修单上的费用）
            if (mb_strlen($subject) < 3 && preg_match('/^.{0,4}'.preg_quote($subject, '/').'(?:单|申请单|申请|记录|单据|表|登记表|审批单)$/u', $name) !== 1) {
                continue;
            }
            $extra = mb_strlen($name) - mb_strlen($subject);
            if ($extra < $min) {
                $min = $extra;
                $best = [$key => $name];
            } elseif ($extra === $min) {
                $best[$key] = $name;
            }
        }
        if (count($best) === 1) {
            return ['key' => (string) array_key_first($best), 'ambiguous' => false, 'names' => array_values($best), 'keys' => array_keys($best)];
        }

        return ['key' => null, 'ambiguous' => count($best) > 1, 'names' => array_values($best), 'keys' => array_map('strval', array_keys($best))];
    }

    /**
     * 审批里有没有这个角色：节点名、按人员项审批的项名、抄送项名。
     * full：「门店店长」整个出现；loose：只对上职务的那一截（节点叫「店长审批」、项叫「主管」）；none：一点都没有。
     */
    private static function roleHit(Blueprint $bp, array $flows, string $role): string
    {
        $texts = [];
        $named = false;
        $byApprover = false;
        foreach ($flows as $f) {
            $labels = self::fieldLabels($bp, (string) ($f['__columnKey'] ?? ''));
            foreach (self::approvalNodes(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $node) {
                if (! str_contains((string) ($node['name'] ?? ''), $role)) {
                    continue;
                }
                $named = true;
                $byApprover = $byApprover || self::approverFits($node, $role, $labels);
            }
        }
        if ($named && ! $byApprover && self::approverTextHit($bp, $flows, $role) === false) {
            return 'name_only';
        }
        foreach ($flows as $f) {
            $key = (string) ($f['__columnKey'] ?? '');
            $labels = [];
            foreach ($bp->fields($key) as $field) {
                $labels[(string) ($field['id'] ?? '')] = (string) ($field['label'] ?? '');
                $labels[(string) ($field['code'] ?? $field['key'] ?? '')] = (string) ($field['label'] ?? '');
            }
            foreach (self::approvalNodes(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $node) {
                $texts[] = (string) ($node['name'] ?? '');
                foreach (['approver', 'cc'] as $k) {
                    $a = is_array($node[$k] ?? null) ? $node[$k] : [];
                    $texts[] = (string) ($a['memberFieldLabel'] ?? '');
                    $id = (string) ($a['memberFieldId'] ?? $a['memberFieldCode'] ?? '');
                    if ($id !== '' && isset($labels[$id])) {
                        $texts[] = $labels[$id];
                    }
                    foreach ((array) ($a['roles'] ?? []) as $r) {
                        $texts[] = is_array($r) ? (string) ($r['name'] ?? $r['label'] ?? '') : (string) $r;
                    }
                }
            }
        }
        $texts = array_values(array_filter($texts, static fn (string $t): bool => trim($t) !== ''));
        foreach ($texts as $t) {
            if (str_contains($t, $role)) {
                return 'full';
            }
        }
        $core = self::core($role);
        foreach ($texts as $t) {
            $plain = (string) preg_replace('/(审批|审核|确认|签批|会签|复核|批准|签字)$/u', '', $t);
            if (($core !== '' && str_contains($t, $core)) || (mb_strlen($plain) >= 2 && str_contains($role, $plain))) {
                return 'loose';
            }
        }

        return 'none';
    }

    /** @return array<string, string> 字段 id / code => 名字 */
    private static function fieldLabels(Blueprint $bp, string $key): array
    {
        $labels = [];
        foreach ($bp->fields($key) as $field) {
            $labels[(string) ($field['id'] ?? '')] = (string) ($field['label'] ?? '');
            $labels[(string) ($field['code'] ?? $field['key'] ?? '')] = (string) ($field['label'] ?? '');
        }
        unset($labels['']);

        return $labels;
    }

    /**
     * 节点的审批人配置能不能算这个角色：按人员项审（项名含这个角色或它的职务那一截）、按角色审、指定了成员；
     * 按主管层级审的，只有「部门经理 / 直属上级 / 领导」这类本来就是上级的角色，或者第 1 级上级审「…主管 / 经理 / 组长」这种直管的人才算。
     */
    private static function approverFits(array $node, string $role, array $labels): bool
    {
        $a = is_array($node['approver'] ?? null) ? $node['approver'] : [];
        $mode = (string) ($a['mode'] ?? '');
        if ($mode === 'memberField') {
            $label = (string) ($a['memberFieldLabel'] ?? '');
            $id = (string) ($a['memberFieldId'] ?? $a['memberFieldCode'] ?? '');
            $label = $label !== '' ? $label : (string) ($labels[$id] ?? '');
            $core = self::core($role);

            return $label !== '' && (str_contains($label, $role) || str_contains($role, $label) || ($core !== '' && str_contains($label, $core)));
        }
        if (in_array($mode, ['member', 'members', 'role', 'roles'], true)) {
            return true;
        }
        if (in_array($mode, ['deptLeader', 'leader', 'multiLeader'], true)) {
            if (preg_match('/^(?:部门|直属|上级|领导|直接上级)|^(?:上级|领导|主管|经理)$/u', $role) === 1) {
                return true;
            }

            return (int) ($a['deptLeaderLevel'] ?? 1) <= 1 && preg_match('/(?:主管|经理|组长|班长|主任|负责人|店长|科长|队长)$/u', $role) === 1;
        }

        // 认不出的配置（发起人自选…）不冤枉
        return $mode !== 'initiator';
    }

    /** 审批人那一侧（人员项名 / 角色名）有没有这个角色 */
    private static function approverTextHit(Blueprint $bp, array $flows, string $role): bool
    {
        foreach ($flows as $f) {
            $labels = self::fieldLabels($bp, (string) ($f['__columnKey'] ?? ''));
            foreach (self::approvalNodes(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $node) {
                foreach (['approver', 'cc'] as $k) {
                    $a = is_array($node[$k] ?? null) ? $node[$k] : [];
                    $id = (string) ($a['memberFieldId'] ?? $a['memberFieldCode'] ?? '');
                    $texts = [(string) ($a['memberFieldLabel'] ?? ''), $id !== '' ? (string) ($labels[$id] ?? '') : ''];
                    foreach ((array) ($a['roles'] ?? []) as $r) {
                        $texts[] = is_array($r) ? (string) ($r['name'] ?? $r['label'] ?? '') : (string) $r;
                    }
                    foreach ($texts as $t) {
                        if ($t !== '' && str_contains($t, $role)) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /** 只有节点名对上时，照实说是谁在审、怎么改成这个人审 */
    private static function nameOnlyWhy(Blueprint $bp, array $flows, string $role): string
    {
        foreach ($flows as $f) {
            foreach (self::approvalNodes(is_array($f['flow']['nodes'] ?? null) ? $f['flow']['nodes'] : []) as $node) {
                if (! str_contains((string) ($node['name'] ?? ''), $role)) {
                    continue;
                }
                $a = is_array($node['approver'] ?? null) ? $node['approver'] : [];
                $level = (int) ($a['deptLeaderLevel'] ?? 1);
                $who = in_array((string) ($a['mode'] ?? ''), ['deptLeader', 'leader', 'multiLeader'], true)
                    ? '提交人的'.($level <= 1 ? '直属上级' : '第 '.$level.' 级上级')
                    : '发起人自己选的人';
                $form = (string) ($f['form_name'] ?? self::formName($bp, (string) ($f['__columnKey'] ?? '')));

                return '「'.$form.'」的「'.$node['name'].'」实际由'.$who.'审，不一定是'.$role.'（平台不能按职务名找审批人）；'
                    .'要让'.$role.'本人审，可以说「'.$form.'加一个「'.$role.'」人员项，这一步改由它审」';
            }
        }

        return '审批节点名里有「'.$role.'」，但审批人不是按这个角色配的';
    }

    /** 「门店店长」→「店长」，「财务经理」→「经理」前带一个字（「务经理」不要）：取后缀 + 前面一截里能单独成立的部分 */
    private static function core(string $role): string
    {
        if (preg_match('/(店长|厂长|部长|组长|班长|科长|处长|院长|校长|站长|所长|队长|行长|局长|总经理|董事长|总监|老板)$/u', $role, $m) === 1) {
            return $m[1];
        }

        return '';
    }

    /** @return list<array> 所有审批节点（含分支里的） */
    public static function approvalNodes(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['type'] ?? '') === 'approval' || isset($node['approver'])) {
                $out[] = $node;
            }
            foreach ((array) ($node['branches'] ?? []) as $b) {
                if (is_array($b)) {
                    array_push($out, ...self::approvalNodes((array) ($b['children'] ?? [])));
                }
            }
        }

        return $out;
    }

    /** @return list<array> 所有分支条件 */
    public static function rules(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            foreach ((array) ($node['branches'] ?? []) as $b) {
                if (! is_array($b)) {
                    continue;
                }
                foreach ((array) ($b['condition']['rules'] ?? []) as $r) {
                    if (is_array($r)) {
                        $out[] = $r;
                    }
                }
                array_push($out, ...self::rules((array) ($b['children'] ?? [])));
            }
        }

        return $out;
    }

    /** 「超过 3000」和分支「≥ 3000」「> 3000」都算这一档；方向要一样（上 / 下） */
    private static function sameSide(string $ruleOp, string $wishOp): bool
    {
        $up = ['gt', 'gte', '>', '>='];
        $down = ['lt', 'lte', '<', '<='];

        return (in_array($ruleOp, $up, true) && in_array($wishOp, $up, true)) || (in_array($ruleOp, $down, true) && in_array($wishOp, $down, true));
    }

    public static function fmt(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.');
    }

    private static function formName(Blueprint $bp, string $key): string
    {
        return (string) ($bp->findColumn($key)['name'] ?? $key);
    }

    /** 回复里说的那一句要求 */
    public static function describe(array $wish): string
    {
        // 承接前半句的（「超过的要院长审批」）连前半句一起说，不然客户看不出说的是哪张单、多少钱
        // 复测 F13：长句只留冒号后面那段（「我们是社区诊所，要管…：药品报损不超过两千元由组长审批」→ 后半段），
        // 太长从前面截——审批要求在句尾，从头截会把「院长审批」截掉
        $tail = static function (string $x): string {
            $x = trim($x);
            if (mb_strlen($x) > 24 && preg_match('/[：:]([^：:]{4,})$/u', $x, $m) === 1) {
                $x = trim($m[1]);
            }

            return $x;
        };
        $said = $tail((string) $wish['said']);
        $context = $tail((string) ($wish['context'] ?? ''));
        if ($context !== '' && ! empty($wish['inherited']) && ! str_contains($said, $context)) {
            $said = $context.'，'.$said;
        }

        return mb_strlen($said) > 40 ? '…'.mb_substr($said, -39) : $said;
    }
}
