<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\ExtWords;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;

/**
 * 从客户的原话里读出和「目录放多少、放什么」有关的几件事：说没说数量（是照数、至少还是最多）、
 * 要的是一套系统还是一张表（规模档）、要不要完整、点名了哪些、不要哪些。
 *
 * 只看客户自己说的话、附件，和他在问题卡里亲手选的、填的。模型写的模块说明、按推荐带出来的答案不算 ——
 * 那些里面什么名字都有。纯规则，不调模型。
 */
final class UserWish
{
    private const NUMBER = '(\d{1,3}|[一二两三四五六七八九十]{1,3})';

    /** 明说要小的：这几个词一出现就是精简档（完整除外） */
    private const LITE_SURE = '/精简|简易|轻量|小工具|(?:先|只)(?:做|搭|建)核心|最简单?的?版/u';

    /**
     * 挂扩展时程序自动拼在前面的那一句（前端 use-ai-tool-picker.ts 的 composeBindInstruction），带 toolId= 的才算：
     * 不是客户说的，里面的「小工具」和扩展自己的名字不能拿来判断要大要小。
     * 只在扩展中心总开关开着时去；关着和以前一样。去掉以后，明说了要一套的（ASKS_SYSTEM）才往大了搭，其余仍按精简
     * （以前靠这句里的「小工具」三个字碰巧判成精简）：客户只是挂了个扩展，不能因此多搭几十张、多收点数。
     */
    private const BIND_LINE = '/把 ?(?:AI ?小工具|扩展中心|扩展) ?「(?:(?!把 ?(?:AI ?小工具|扩展中心|扩展) ?「)[^\n]){1,100}?」（toolId=\d+）挂到(?:合适的|「[^\n]{1,100}?」)表单上(?:，出参回填到同名字段，没有的字段新建。|。)?/u';

    /** 要的是一套系统 */
    private const SYSTEM = '/一套|系统|平台|体系|大项目|全公司|全厂|整套|一体化|全流程/u';

    /**
     * 挂扩展时才用：明说要搭一套系统，三种说法：
     *   做 / 搭 / 建 / 要 一套（一整套）…系统；做 / 搭 / 建 / 要 个（整个）…系统；做 / 搭 / 建 …系统，或「把整套…系统搭起来」。
     * 只是提到系统、平台、公司的不算（同步到 ERP 系统、接到安全平台、给全公司用）；拿不准的也不算，
     * 目录确认卡上有三档，嫌少随时能换大的。
     */
    private const ASKS_SYSTEM = '/(?<![自的所已在到])(?:做|搭|建|要|来|弄|搞|整|开发|设计)(?:成|出|起|起来|好|上|立|设|有)?(?:一整套|一套|整套)(?:'.self::PLAIN.'(?:系统|平台|体系|软件)(?!的?(?:操作|使用|手册|说明|培训|账号))|(?=$|[，,。；;！!？?、\s]|吧|啊|呀))'
        .'|(?<![自的所已在到])(?:做|搭|建|要|来|弄|搞|整|开发|设计)(?:成|出|起|立|设)?(?:一个|整个|个)'.self::PLAIN.'(?:系统|平台)'.self::STOP
        .'|(?<![自的所已在到])(?:做|搭|搭建|建|建立|建设|开发|设计)(?:成|出)?(?=[^，,。；;！!？?、\s]{2})'.self::PLAIN.'(?:系统|平台)'.self::STOP
        .'|(?:一整套|一套|整套|整个)'.self::PLAIN.'(?:系统|平台|体系)(?:都|给我|帮我)?(?:搭|建|做)(?:起来|出来|好|全|齐)/u';

    /** 中间是在说做什么的；有「接到、同步、从、给」这类就是在说和别的系统怎么连 */
    private const PLAIN = '(?:(?!对接|接入|接到|接进|连到|连接|连上|同步|推送|推到|传到|传给|上传|上报|报送|导入|导出|导到|发到|登录|进入|到(?!货|期)|从|跟|给(?!排水)|让|能(?!源|耗|力|效)|把|放在|完|按钮|字段|提醒|表单|报表|一张|系统|平台)[^，,。；;！!？?、\s]){0,20}';

    private const STOP = '(?=$|[，,。；;！!？?、\s]|吧|啊|呀|哦|就行|就好|即可|给|来|管|要|能)';

    /** 说了不是要做、以后再做、现在已经有的那半句 */
    private const NOT_NOW = '/(?:不是|不想|不打算|没打算|没想|(?<![特分类级识区个性])别|不必|并非|以后|将来|下一期|二期|已经|已有|之前|原来)[^，,。；;！!\n]*/u';

    /**
     * 狠测 K2 / P1：小厂、二十来人、「别搞太复杂」—— 就算说了「一套」，也按精简档建，不按行业完整体系铺 40 张。
     * 「不复杂」「复杂的审批」这类不是在说要简单。
     */
    private const SMALL = '/(?:表|表单|表格|单子|单据)(?:别|不要|不用|不想)(?:搞|弄|建|做)?得?(?:太多|那么多|这么多)|(?:别|不要)(?:搞|弄|建|做)?(?:太多|那么多)(?:张)?(?:表|表单|单子)|(?:表|表单|单子)[^，,。；;\n]{0,4}少一?(?:点|些)|少(?:一)?(?:点|些)(?:表|表单|单子)|(?:别|不要|不用|不想|不必)(?:搞|弄|整|做|太)?得?(?:太|那么|这么|过于)?复杂|简单(?:点|些|一点|一些)|(?:越|尽量)简单|简简单单|小厂|小公司|小作坊|小团队|小门店|人不多|就几个人|(?<![\d一二两三四五六七八九十百])(?:[一二两三四五]十|十|[1-5]\d|[2-9]|[一二两三四五六七八九])\s*(?:(?:来|多)(?:个|号)?人|(?:个|号)?人(?:左右|上下|的(?:公司|厂|小厂|团队|小团队)))/u';

    /** 「测试我们就记记缺陷」：某一块只要其中一样（topic, keep） */
    private const NARROW = '/(\p{Han}{2})(?:我们|咱们|这块|这边|方面|的话|上)?(?:就|只)(?:是)?(?:记|做|管|要|用|登记){1,2}(?:一下|一记)?(\p{Han}{2})/u';

    /** 拿来当「某一块」不算数的词 */
    private const NARROW_STOP = ['我们', '咱们', '主要', '其实', '现在', '目前', '平时', '这个', '那个', '一般', '就是', '大家', '公司', '我这', '先把'];

    /** 只像一张表的说法：「一张表」「一个台账」「登记一下」，说了系统时不算 */
    private const LITE_WEAK = '/一张表|一个表格?|一个台账|登记一下|记一下就行/u';

    /** 客户明确说的张数，没说是 null */
    public readonly ?int $count;

    /**
     * 张数是什么意思：exact 就要这么多（「就要 / 只要 / 一共 N 张」）；floor 至少这么多、再按行业补齐
     * （「N 张左右 / 起步 / 以上 / 至少 N 张」）；cap 不超过（「最多 / 不超过 N 张」）。没说数量是空串。
     */
    public readonly string $countMode;

    /** 说了要完整 / 全部 */
    public readonly bool $full;

    /** 规模档：lite 精简 / standard 标准 / full 完整；话里看不出来是 null（由 OutlinePhase 按蓝本大小定） */
    public readonly ?string $size;

    /** 狠测 K2 / P1：小厂、几十人、别搞太复杂 */
    public readonly bool $small;

    /** 复测 F5 · G6：认出「小」的那几个字（客户原话），回复只能引这个，不能替客户编「别搞太复杂」 */
    public readonly string $smallSaid;

    /** @var list<array{0: string, 1: string}> 「测试就记缺陷」→ [测试, 缺陷] */
    public readonly array $narrow;

    private readonly string $text;

    /** 复测 F18（HK18 · B-G1）：没折叠过的原话（留着「」引号：引号里是客户点名的字段名 / 选项，不是表名） */
    private readonly string $raw;

    private readonly string $refused;

    /** @var array<int, string> */
    private readonly array $choices;

    /**
     * @param  array<int, string>  $sayings  按说话先后
     * @param  array<int, string>  $tables  附件里的工作表、单据名称
     * @param  array<int, string>  $choices  问题卡里客户自己选的选项（推荐带出来的不算）
     */
    public function __construct(array $sayings, private readonly array $tables = [], array $choices = [])
    {
        // 选项是我们写的话，只拿来认名字，不从里面读张数和「完整」；「暂不做检验」这类否定选项什么都没点
        $this->choices = array_values(array_filter($choices, static fn (string $c): bool => preg_match('/^(?:不|暂不|暂时没|没有|无|几乎没|基本没|基本不|完全不|都没有|均)/u', trim($c)) !== 1));
        $count = null;
        $mode = '';
        $full = false;
        $wanted = [];
        $refused = [];

        $dropBindLine = ExtWords::on(); // 没有框架环境、读不到开关都当关着
        $bound = 0; // 去掉了几句

        foreach ($sayings as $saying) {
            if ($dropBindLine) {
                $saying = preg_replace(self::BIND_LINE, '', $saying, -1, $hits) ?? $saying;
                $bound += (int) $hits;
            }
            // 「不要危化品」之后的半句是不要的；「不要漏掉合同」「不要太多」不是
            preg_match_all('/(?:不要|不用|不需要|用不着|无需|暂不|先不|不做|不含|不包括|去掉)(?!漏|少|忘|太|超|多)[^，,。；;！!\n]*/u', $saying, $no);
            $refused = [...$refused, ...$no[0]];
            $rest = str_replace($no[0], ' ', $saying);
            $wanted[] = $rest;

            // 后说的算数：先说「要完整」，后来说「先做 10 张」，就是 10 张
            $said = self::countIn($rest);

            if ($said !== null) {
                [$count, $mode, $full] = [$said[0], $said[1], false];
            } elseif (preg_match('/(?<![不欠])完整(?!性|度)|全部(?!员工|人员|门店|部门|客户|数据|记录|订单|由|是|用)|全套|全都要|一次性?(?:做|建|搭)?(?:完|全|齐|到位)/u', $rest) === 1) {
                [$count, $full] = [null, true];
            }
        }

        $this->count = $count;
        $this->countMode = $mode;
        $this->full = $full;
        $this->small = preg_match(self::SMALL, implode("\n", $wanted), $smallHit) === 1;
        $this->smallSaid = $this->small ? trim((string) $smallHit[0]) : '';
        $size = self::sizeOf(implode("\n", $wanted), $full, $this->small);
        // 说了张数的照张数来，不套精简
        $unsure = $size === null || ($size === 'standard' && preg_match(self::ASKS_SYSTEM, (string) preg_replace(self::NOT_NOW, ' ', implode("\n", $wanted))) !== 1);
        $this->size = $bound > 0 && $count === null && $unsure ? 'lite' : $size;
        $narrow = [];
        foreach ($wanted as $line) {
            if (preg_match_all(self::NARROW, $line, $hits, PREG_SET_ORDER) > 0) {
                foreach ($hits as $hit) {
                    if (! in_array($hit[1], self::NARROW_STOP, true) && $hit[1] !== $hit[2]) {
                        $narrow[] = [$hit[1], $hit[2]];
                    }
                }
            }
        }
        $this->narrow = $narrow;
        $this->text = FormConcept::fold(implode("\n", $wanted));
        $this->raw = implode("\n", $wanted);
        $this->refused = FormConcept::fold(implode("\n", $refused));
    }

    public static function of(AiGenSession $session, Blueprint $blueprint): self
    {
        $picked = ClarifyService::chosenByUser($blueprint);
        $said = AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where('role', 'user')
            ->where('is_conversation', true)
            ->whereIn('stage', [Stage::Intent->value, Stage::Clarify->value, Stage::Outline->value])
            ->orderBy('id')
            ->limit(30)
            ->pluck('content')
            ->all();
        $tables = [];

        foreach (app(SessionContextBridge::class)->attachmentTables($session) as $file) {
            foreach ([...(array) ($file['sheets'] ?? []), ...(array) ($file['forms'] ?? [])] as $table) {
                $tables[] = (string) ($table['name'] ?? $table['title'] ?? '');
            }
        }

        return new self(
            array_values(array_unique([trim((string) $session->intent_text), ...array_map('trim', $said), ...$picked['written']])),
            $tables,
            $picked['options'],
        );
    }

    /** 客户点名要这张表单：说了全名、附件里就有这张表、或者在问题卡里自己选了它 */
    public function names(string $formName): bool
    {
        $name = FormConcept::fold($formName);

        if (mb_strlen($name) < 2 || $this->refuses($formName)) {
            return false;
        }

        $base = FormConcept::base($formName);

        if (str_contains($this->text, $name) || (mb_strlen($base) >= 4 && str_contains($this->text, $base))) {
            return true;
        }

        foreach ($this->choices as $choice) {
            // 选项是简称：「高处作业」说的是「高处作业许可证」，「客户回访」说的是「客户回访与服务」
            foreach (preg_split('/[+＋、，,\/；;（）()]+/u', $choice) ?: [] as $part) {
                $part = FormConcept::fold($part);

                if (str_contains($part, $name) || (mb_strlen($part) >= 3 && str_starts_with($name, $part))) {
                    return true;
                }
            }
        }

        foreach ($this->tables as $table) {
            if ($table !== '' && FormConcept::same(['name' => $table], ['name' => $formName])) {
                return true;
            }
        }

        return false;
    }

    /** 话里沾到边：「客户」之于「客户档案」，「检维修」之于「设备设施与检维修」 */
    public function touches(string $name): bool
    {
        foreach (preg_split('/[与和及、\/（）()\s]+/u', $name) ?: [] as $part) {
            $part = FormConcept::base($part);

            if (mb_strlen($part) >= 2 && str_contains($this->text.FormConcept::fold(implode('', $this->choices)), $part)) {
                return true;
            }
        }

        return false;
    }

    public function refuses(string $formName): bool
    {
        $name = FormConcept::fold($formName);

        return $name !== '' && $this->refused !== '' && str_contains($this->refused, $name);
    }

    /** 客户的话（折叠过、去掉了说不要的那半句） */
    public function plainText(): string
    {
        return $this->text;
    }

    /** 复测 F18：话里引号外面的部分（折叠后），引号里点名的字段名 / 选项去掉 */
    public function textOutsideQuotes(): string
    {
        return FormConcept::fold((string) preg_replace('/「[^」]*」|“[^”]*”|"[^"]*"|『[^』]*』/u', '', $this->raw));
    }

    /** 话里说到了这个词（折叠后比；说了不要的那半句不算） */
    public function says(string $term): bool
    {
        $term = FormConcept::fold($term);

        return mb_strlen($term) >= 2 && str_contains($this->text, $term);
    }

    /**
     * 「测试我们就记记缺陷」：这张表（或它所在的模块）属于「测试」这一块、又不是「缺陷」那一样 —— 不建。
     */
    public function narrowedOut(string $formName, string $moduleName = ''): bool
    {
        foreach ($this->narrow as [$topic, $keep]) {
            if (str_contains($formName, $keep)) {
                continue;
            }

            if (str_contains($formName, $topic) || ($moduleName !== '' && str_contains($moduleName, $topic))) {
                return true;
            }
        }

        return false;
    }

    /** 完整 > 明说要小 > 小厂 / 别太复杂 > 要一套系统 > 只像一张表 */
    private static function sizeOf(string $text, bool $full, bool $small = false): ?string
    {
        return match (true) {
            $full => 'full',
            preg_match(self::LITE_SURE, $text) === 1 => 'lite',
            $small => 'lite',
            preg_match(self::SYSTEM, $text) === 1 => 'standard',
            preg_match(self::LITE_WEAK, $text) === 1 => 'lite',
            default => null,
        };
    }

    /** @return array{0: int, 1: string}|null 张数和它的意思（exact / floor / cap） */
    private static function countIn(string $text): ?array
    {
        // 「现在有 30 张表」说的是现状，不是要求
        $pattern = '/(?<![第\d])'.self::NUMBER.'\s*(?:多|来|几)?\s*[张个份]\s*(?:核心|主要|基本)?\s*(?:表单|表格|表(?!示|明|现|达)|单据|台账)(?![^，。；\n]{0,4}(?:系统|管理|应用|平台|软件))/u';

        if (preg_match_all($pattern, $text, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === 0) {
            // 复测 F8 · K2：「表别太多，十张以内」「表单十张以内」「十来张就够」——「张」后面没跟「表」，前面刚说过表
            $loose = '/(?:表|表单|表格|单据|单子|台账)[^。；;\n]{0,10}?(?<![第\d])'.self::NUMBER.'\s*(?:来|几)?\s*张\s*(?=以内|之内|以下|左右|上下|就够|就行|就好|足够|为限|吧|$|[，,。；;！!\s])/u';

            // 「不超过十二张」「十张以内」：限定词本身就说明在讲总数
            $bounded = '/(?:(?:不(?:要)?超过|最多|控制在|别超过)\s*(?<![第\d])'.self::NUMBER.'\s*张|(?<![第\d])'.self::NUMBER.'\s*张\s*(?=以内|之内))/u';

            // 复测 F10 · K2：「表格不要超过12个」「单据最多6种」「表单数量10个以内」——量词是个 / 种 / 类，前面说的是表
            $unit = '/(?:表单|表格|表(?!示|明|现|达)|单据|单子|台账)(?:的)?(?:数量|个数|种类|总数)?[^。；;\n]{0,6}?(?:(?:不(?:要)?超过|最多|控制在|别超过|不多于)\s*(?<![第\d])'.self::NUMBER.'\s*(?:个|种|类)|(?<![第\d])'.self::NUMBER.'\s*(?:个|种|类)\s*(?=以内|之内|以下|左右|上下))/u';
            // 复测 F10 · K2：单说「十来张就行」「二十来张吧」——「来张」本身就是在估总数（照片另判）
            $about = '/(?<![第\d])'.self::NUMBER.'\s*来\s*张\s*(?=以内|之内|左右|就够|就行|就好|足够|吧|$|[，,。；;！!\s])/u';

            // 复测 F11：「十张八张的」「八张十张就够」——两个数说的是一个范围，按大的那个当上限（照片另判）
            if (preg_match('/(?<![第\d])'.self::NUMBER.'\s*张\s*'.self::NUMBER.'\s*张/u', $text, $pair, PREG_OFFSET_CAPTURE) === 1
                && preg_match('/照片|图片|相片|拍|附件|签/u', mb_substr(substr($text, 0, $pair[0][1]), -8).mb_substr(substr($text, $pair[0][1] + strlen($pair[0][0])), 0, 6)) !== 1) {
                $hi = max(self::number($pair[1][0]), self::number($pair[2][0]));
                if ($hi > 0) {
                    return [$hi, 'cap'];
                }
            }
            if (preg_match($loose, $text, $m, PREG_OFFSET_CAPTURE) !== 1 && preg_match($bounded, $text, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1
                && preg_match($unit, $text, $m, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL) !== 1 && preg_match($about, $text, $m, PREG_OFFSET_CAPTURE) !== 1) {
                return null;
            }
            if (($m[1][0] ?? null) === null) {
                $m[1] = $m[2];
            }
            // 「照片不超过3张」「拍3张以内」「十张以内的照片」说的是照片
            if (preg_match('/照片|图片|相片|拍|附件|签/u', mb_substr(substr($text, 0, $m[0][1]), -8).mb_substr(substr($text, $m[0][1] + strlen($m[0][0])), 0, 6)) === 1) {
                return null;
            }
            $number = self::number($m[1][0]);
            $end = $m[0][1] + strlen($m[0][0]);
            $after = mb_substr(substr($text, $end), 0, 8);
            $before = mb_substr(substr($text, 0, $m[1][1]), -8);
            // 「不超过12个」「最多6种」：限定词在命中的那一段里
            $head = substr($m[0][0], 0, max(0, $m[1][1] - $m[0][1]));
            if (preg_match('/(?:不(?:要)?超过|最多|控制在|别超过|不多于)\s*$/u', $head) === 1) {
                $before .= '最多';
            }

            return $number > 0 ? [$number, self::modeOf($before, (string) $m[1][0].'张', $after)] : null;
        }

        $sum = 0;
        $modes = [];

        foreach ($found as $hit) {
            $number = self::number($hit[1][0]);
            $before = mb_substr(substr($text, 0, $hit[0][1]), -8);

            if ($number === 0 || preg_match('/(?:现有|现在|目前|原来|已有|已经|每|这|那|其中|(?<![要需])有)[^，。；]{0,3}$/u', $before) === 1) {
                continue;
            }

            $mode = self::modeOf($before, $hit[0][0], mb_substr(substr($text, $hit[0][1] + strlen($hit[0][0])), 0, 8));

            // 说了总数就以总数为准，后面的「一张记设备、一张记维修」是在解释
            if (preg_match('/(?:只要|只需要?|只做|只建|就要|就做|就建|仅需?|一共|总共|合计|控制在|不(?:要)?超过|最多|至少|不少于|起码|最少|大概|大约|先做|先建|先搭)[^，。；]{0,4}$/u', $before) === 1) {
                return [$number, $mode];
            }

            $sum += $number;
            $modes[$mode] = true;
        }

        // 单单一句「一张表」多半是在描述某一张，不是在限定总数
        return $sum > 1 ? [$sum, count($modes) === 1 ? (string) array_key_first($modes) : 'exact'] : null;
    }

    /**
     * 「40 张左右 / 起步 / 以上」「至少 40 张」是下限，要按行业体系往上补；「最多 / 不超过 30 张」是上限；
     * 其余（「就要 / 只要 / 一共 / 大概 N 张」）照数。
     */
    private static function modeOf(string $before, string $hit, string $after): string
    {
        return match (true) {
            preg_match('/(?:至少|不少于|起码|最少)[^，。；]{0,4}$/u', $before) === 1,
            preg_match('/\d\s*多|[一二两三四五六七八九十]多/u', $hit) === 1,
            preg_match('/^\s*(?:左右|起步|以上|往上|打底|起|上下)/u', $after) === 1 => 'floor',
            preg_match('/(?:最多|不(?:要)?超过|控制在|别超过)[^，。；]{0,4}$/u', $before) === 1,
            preg_match('/^\s*(?:以内|之内|以下)/u', $after) === 1 => 'cap',
            default => 'exact',
        };
    }

    private static function number(string $raw): int
    {
        if (ctype_digit($raw)) {
            return (int) $raw;
        }

        $digits = ['一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];

        if (! str_contains($raw, '十')) {
            // 「一两张」按多的算；「三五张」同理
            return max(array_map(static fn (string $c): int => $digits[$c] ?? 0, mb_str_split($raw)));
        }

        [$tens, $ones] = explode('十', $raw, 2);

        return ($tens === '' ? 1 : $digits[$tens] ?? 1) * 10 + ($ones === '' ? 0 : $digits[$ones] ?? 0);
    }
}
