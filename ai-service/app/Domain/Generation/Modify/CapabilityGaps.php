<?php

namespace App\Domain\Generation\Modify;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldMutator;

/**
 * 用户要的是「平台能力」，不是「多一个字段」：提醒、定时统计、谁能看到哪些数据、自动计算。
 *
 * 这几样对话修改要么做不了（提醒、数据可见范围、公式），要么只能用报表做（定时统计）。
 * 实测里模型拿一个「已提醒 / 未提醒」单选、一张手填的「月度排名」表、两个「店长」人员项冒充，
 * 然后回复「已加自动提醒 / 每月自动统计 / 店长只看本店」。这里按用户原话和方案文字认出这类需求，
 * 再看实际改动里有没有真正的平台能力：没有就照实说做不到，并说清楚在平台哪里能配、或者换什么说法。
 *
 * 认的标准（狠测 2026-12-17 P3 之后收紧，product/studio-handoff/D2-误报与能力问答.md）：
 *  - 只认「要系统自己去做某件事」的说法：自动派给谁、按时统计、到点提醒、扫码填、发短信；
 *  - 系统里已有的名字（单据名、填写项、选项、审批步骤、报表名）先抹掉再认 ——「派单与完工」这张单子、
 *    「派单时间」这一项、「已提醒」这个选项都不是在要能力；
 *  - 「不用提醒」「别自动算」这类否定的不算；
 *  - 光说「派单」「看不到」不算：前者是业务名词，后者多半是在抱怨（「我看不到总费用」）。
 *
 * 替代说法以 resources/guide/kb 为准（message.date-remind、message.sms-notice、message.qr-fill、message.qr-asset、
 * message.qr-field-print、form.public-fill、tools.survey-to-form、data.publish-form、form.field-permission、form.formula-basic、
 * form.write-back、approval.notify、approval.timeout、form.ocr、ai.bind-tool）。知识库改了这里跟着改。
 */
final class CapabilityGaps
{
    public const REMINDER = 'reminder';

    public const SMS = 'sms';

    public const SCHEDULED_STATS = 'scheduled_stats';

    public const VISIBILITY = 'visibility';

    public const FIELD_VISIBILITY = 'field_visibility';

    public const FORMULA = 'formula';

    public const UNIQUE = 'unique';

    public const VALIDATE = 'validate';

    public const DISPATCH = 'dispatch';

    public const SCAN = 'scan';

    /** 流程走完 / 做完自动生成另一张单（平台「生成规则」）。R2 起对话里能配（Ops/DocRuleOps set_doc_rule），这次没配上才说 */
    public const AUTO_CREATE = 'auto_create';

    /** 把老数据搬到另一张单（第一期「挪」不搬数据，契约 43 · 4.4） */
    public const MIGRATE = 'migrate';

    /** 数字：阿拉伯数字或中文 */
    // ---- W3：表单上平台没有的两样 ----
    /** 定位 / 经纬度：平台没有定位控件（kb form.location-map） */
    public const LOCATION = 'location';

    /** 手写签名：表单没有签名控件，审批节点能签、打印能留签字栏（kb form.signature / print.signature-field） */
    public const SIGNATURE = 'signature';

    /** 复测 F12（HK12）：自动打电话 / 语音外呼：平台没有 */
    public const PHONE = 'phone';

    /** 复测 F12（HK12）：连电子秤 / 地磅 / 传感器等硬件自动读数：平台没有 */
    public const DEVICE = 'device';

    /** H3（2026-12-20）：回写原单据（生成规则里能配，对话里能配）；跨表加减（扣库存）做不到（kb form.write-back） */
    public const WRITE_BACK = 'write_back';

    /** H3：审批消息 —— 待办 / 结果 / 催办 / 退回平台自动发站内信，不用配；「审批」节点没有超时提醒（kb approval.notify、approval.timeout） */
    public const APPROVAL_NOTICE = 'approval_notice';

    /** H3：拍照识别（OCR）—— 用 AI 小工具（kb form.ocr、ai.bind-tool），对话里能挂 */
    public const OCR = 'ocr';

    /** H3：语音输入 —— H1（12-20）起对话里能给单行 / 多行文字项开（update_field / add_field 的 voiceInput） */
    public const VOICE = 'voice';

    private const NUM = '[一二三四五六七八九十两半\d]+';

    /**
     * 每条都要求「让系统自己去做」的说法。正反例见 tests/Unit/CapabilityGapsTest.php（狠测原话）。
     *
     * @var array<string, string>
     */
    private const PATTERNS = [
        // 「提醒」「催办」本身就是要系统去提醒；「到期 / 超时 ... 告诉我」「提前三天」同理
        self::REMINDER => '/(提醒|催办|到期前|快到期|(到期|超期|逾期|截止|超时|超过[^，。；]{0,6}(天|小时))[^，。；]{0,10}(告诉|通知|说一声|发(个|条)?(消息|信息))|提前\s*'.self::NUM.'\s*(天|小时|个月|周))/u',
        self::SMS => '/((发|收|推|用|走)[^，。；]{0,4}短信|短信[^，。；]{0,4}(提醒|通知|告诉|发))/u',
        // 定时出数 / 定时发给谁。单说「每个店的排名」「哪个小区最多」不算：D1 起排名报表（rank_count / rank_amount，
        // Artifacts/RankingDataFlows.php）在对话里就能加；只有「每月自动统计」「定时发给我」才是缺口
        self::SCHEDULED_STATS => '/((每月|每周|每天|每日|每个月|每个星期|每周一|月底|月初|周末|按时|到点)[^，。；]{0,10}自动[^，。；]{0,8}(统计|出个?数|汇总|排名|排行|报表|发|推|送)|(统计|报表|排名|排行|汇总)[^，。；]{0,8}(定时|自动)(发|推|送)|定时[^，。；]{0,8}(统计|汇总|出|排名|排行|报表|发|推|送)|(每月|每周|每天|每日|每个月|每个星期|月底|月初|周末)[^，。；]{0,12}(发|推|送)(给|到)|自动(发|推|送)[^，。；]{0,4}(给|到)[^，。；]{0,10}(统计|报表|排名|排行|汇总|数))/u',
        self::VISIBILITY => '/(只(能)?看(到)?(自己|本|他自己|她自己)|看不到别(人|的|家)|数据隔离|可见范围|数据权限|只显示本|按(角色|岗位|身份|职位)[^，。；]{0,4}(看|显示|分)|各看各的|不同的?(人|角色|岗位)[^，。；]{0,6}看(到)?的?(不一样|不同))/u',
        // 要某些人看不到某一项。光说「看不到」多半是在抱怨（「我看不到总费用」），要有「不让 / 别让 / 对谁隐藏」或说了是谁看不到
        self::FIELD_VISIBILITY => '/((不让|不给|别让|不能让|不要让)[^，。；]{0,8}看|对[^，。；]{1,6}(隐藏|保密)|(让|叫)[^，。；]{1,8}看不(到|见)|(员工|店员|师傅|前台|他们|她们|别人|外人|客户|业主|司机|销售|普通员工|下面的人|底下的人)[^，。；]{0,4}看不(到|见))/u',
        self::FORMULA => '/(自动(算|计算|合计|加总|求和|乘|相加|汇总金额)|公式)/u',
        self::UNIQUE => '/(不能重复|不许重复|不准重复|别重复|防止重复|重复(了)?[^，。；]{0,4}(提示|提醒|报错|拦)|查重|重复录|录重)/u',
        self::VALIDATE => '/(校验|格式不对|格式错|填错[^，。；]{0,6}(提示|拦|报错)|必须是\s*[\d一二三四五六七八九十]+\s*位|(手机号|身份证|电话)[^，。；]{0,6}(对不对|格式|填错))/u',
        // 「派单」是业务名词（「派单与完工」「派单那张」），只有要系统自己分派时才算
        self::DISPATCH => '/(自动(分配|分给|分派|派单|派给|派到|派|指派|转给|分)|轮流[^，。；]{0,4}(分|派|给|接)|按(规则|顺序|区域|片区|小区|楼栋|距离|技能|排班)[^，。；]{0,6}自动(分|派|给)|夜间[^，。；]{0,4}(分|派)|系统(自己)?[^，。；]{0,4}(派|分)给|没人(派|接|管)[^，。；]{0,10}(自动|系统)[^，。；]{0,4}(派|分|给))/u',
        self::SCAN => '/(扫(个|一个|一下|一扫)?\s*(码|二维码|条码|条形码)|扫一扫)/u',
        // 「整改完了自动生成复查单」「审批通过后生成采购订单」。「自动生成单号 / 编号」「自动出报表」不算；已有的单据名先抹成 □
        self::AUTO_CREATE => '/(自动(生成|新建|创建|新开|建|开|出|产生|转成?|下推)(一张|一个|张|个|一条|条)?[^，。；]{0,8}?(单|(?<!报)表|记录|□)(?!号|码|编号|头)|(结束|通过|走完|完成|完了|做完|办完|批完|修完|改完)[^，。；]{0,4}(就|后|之后|以后|了)?[^，。；]{0,3}(生成|新建|新开|开|出)(一张|一个|张|个|一条)?[^，。；]{0,6}?(单|(?<!报)表|□)(?!号|码|编号|头))/u',
        self::MIGRATE => '/((老|旧|以前|原来|历史|之前|已有|已经填)的?数据|老记录|历史记录)[^，。；]{0,8}(搬|挪|迁|转|移|带|导|同步)|(搬|迁移|转移|挪|带)[^，。；]{0,6}(老|旧|以前|原来|历史|之前)的?数据/u',
        // W3
        self::LOCATION => '/(定位|经纬度|GPS|gps|(打卡|当前|所在|手机)的?位置|地图上[^，。；]{0,4}(标|点|选|显示)|位置[^，。；]{0,4}自动)/u',
        self::SIGNATURE => '/(手写签名|电子签名|签名|签字|签个?字|签一下)/u',
        self::PHONE => '/(打电话|打个电话|电话通知|语音通知|语音电话|外呼|自动拨(打|号)|拨打电话|电话提醒)/u',
        self::DEVICE => '/((连|接|对接|联)(上|通|接)?[^，。；]{0,4}(电子秤|地磅|磅秤|秤|传感器|PLC|plc|仪表|扫码枪|考勤机|门禁))|对接(设备|硬件)|(连|接)(上|通)?(设备|硬件)[^，。；]{0,4}(读|采|自动)|(电子秤|地磅|磅秤|传感器|仪表|设备)[^，。；]{0,6}自动(读|采|传|录)|自动读数|自动采集/u',
        // H3：「审批通过后把状态回写到原单据」「生成后把巡检单改成已下发」「出库后自动扣库存」
        self::WRITE_BACK => '/(回写|写回|反写|((状态|结果|进度|日期|时间|数量)[^，。；]{0,8}(改|写|更新|同步|带)(回|到)[^，。；]{0,6}(原|来源|上游|前面|上一张|那张|之前)[^，。；]{0,6}(单|表|记录))|(扣|减)[^，。；]{0,2}库存|库存[^，。；]{0,6}(自动|跟着)[^，。；]{0,4}(扣|减|加|变|更新))/u',
        // H3：「审批完了会通知吗」「轮到我审批会提醒我吗」「审批超时提醒」
        self::APPROVAL_NOTICE => '/((审批|审核|批|签)(完|好|通过|结束|驳回|退回|拒绝|不通过|下来|了)[^，。；]{0,10}(通知|告诉|提醒|发(个|条)?(消息|信息)|知道|收到)|(审批|审核|待办|待审)[^，。；]{0,6}(通知|消息|提醒|超时|催)|(轮到|该)[^，。；]{0,6}(审批|审核|处理)[^，。；]{0,6}(通知|提醒|告诉|知道)|(审批|审核)[^，。；]{0,4}(超时|超过[^，。；]{0,6}(天|小时)|几天(没|不)批|一直没批|没人批)|(领导|主管|经理|老板)[^，。；]{0,4}(几天|一直|老是)(没|不)批)/u',
        // H3：「OCR 能识别证书吗」「拍照自动识别铭牌」
        // H3：「能语音输入吗」「备注能说话填吗」（「语音通知 / 语音电话」是打电话，归 PHONE）
        self::VOICE => '/(语音(输入|录入|填写?|转(成)?文字|识别|听写)|(说话|口述|用嘴说|讲话)[^，。；]{0,6}(填|录|转成?文字|写进|输入)|说话填表)/u',
        self::OCR => '/(OCR|ocr|文字识别|((拍照|拍张?照片?|上传(图片|照片)|照片|图片|扫描(件)?)[^，。；]{0,8}(识别|自动(填|录|读|带出|提取)))|识别[^，。；]{0,4}(证书|证件|证照|铭牌|身份证|发票|营业执照|执照|名片|车牌|图片|照片|文字|表格))/u',
    ];

    /** 紧挨在说法前面的否定：「不用提醒」「别自动算」「先不排名」 */
    /** 狠测 M5：客户的话里有这些，才算问到了定时 / 推送 */
    private const ASKED_PUSH = '/每月|每周|每天|每日|每个月|每个星期|定时|定期|推送|推给|发给|发到|月底|月初|提醒|通知|到点/u';

    /** 回复里在说「推送 / 定时发」做不到的那句 */
    private const PUSH_TALK = '/定时推送|定时(发|通知|统计)|推送|推给您|推到|发给您|每(月|周|天)自动|自动(把[^，。；]{0,12})?(推|发)/u';

    /**
     * 狠测 M5：客户只说「给我弄张统计表」，模型却补一句「平台没有每月自动把表推给您这种定时推送」—— 答非所问，删掉那一句。
     * 客户自己提了定时、推送、每月这些才留着。
     */
    public static function withoutUnaskedPush(string $reply, string $said): string
    {
        if (preg_match(self::ASKED_PUSH, $said) === 1 || preg_match(self::PUSH_TALK, $reply) !== 1) {
            return $reply;
        }

        $parts = preg_split('/(?<=[。！？!?\n])/u', $reply) ?: [$reply];
        $kept = array_filter($parts, static fn (string $p): bool => preg_match(self::PUSH_TALK, $p) !== 1);

        return trim(implode('', $kept));
    }

    private const NEGATED = '/(不用|不要|不需要|别|无需|先不|不必|用不着|没必要|不想)[^，。；]{0,3}$/u';

    /**
     * 这段话里要了哪些平台能力。
     *
     * @param  list<string>  $names  系统里已有的名字（单据、填写项、选项、步骤、报表）：先抹掉再认
     * @return list<string>
     */
    public static function requested(string $text, array $names = []): array
    {
        $raw = $text;
        $text = self::mask($text, $names);
        $found = [];

        foreach (self::PATTERNS as $kind => $pattern) {
            if (self::asks($pattern, $text)) {
                $found[] = $kind;
            }
        }

        // 复测 F17（HK17 · S-B1）：不带「自动」的生成说法（「…不合格的，回头给开一张返工单」）也是要自动生成
        if (! in_array(self::AUTO_CREATE, $found, true) && \App\Domain\Generation\DocRules\RuleTrigger::says($text)) {
            $found[] = self::AUTO_CREATE;
        }

        // 复测 F16（HK16 · B-G3）：「护士长签字就行 / 店长签个字」是审批，不是要手写签名——每处签字说法都在审批语境里就不算
        if (in_array(self::SIGNATURE, $found, true)) {
            $plain = false;
            // 复测 F21（HK21 · G-4）：客户说了「签字就是审批通过的意思 / 不用手写签名」——这段话里的「签字」都是审批，不再列成做不到
            $signIsApproval = preg_match('/签字(?:就|即|也)?(?:是|算|等于|指|代表|当作?)(?:审批|审核|批准|同意|批了|通过)|(?:不用|不需要|无需|不要|不必|用不着)(?:手写)?(?:签名|签字)/u', $raw) === 1;
            foreach (preg_split('/[，,。；;！!？?\n]+/u', $raw) ?: [] as $clause) {
                if ($signIsApproval && preg_match('/电子签|签字栏|签字页|打印|纸质|纸上|打出来/u', $clause) !== 1
                    && (preg_match('/手写|亲笔|手签|签名/u', $clause) !== 1 || preg_match('/不用|不需要|无需|不要|不必|用不着/u', $clause) === 1)) {
                    continue;
                }
                if (preg_match(self::PATTERNS[self::SIGNATURE], $clause) === 1 && ! \App\Domain\Generation\Followthrough\ApprovalWish::approvalSign($clause)) {
                    $plain = true;
                    break;
                }
            }
            if (! $plain) {
                $found = array_values(array_diff($found, [self::SIGNATURE]));
            }
        }

        // H3：「审批完了提醒申请人」「审批超时提醒」说的是审批消息，不是表单日期提醒；话里有日期提醒的说法才两样都算
        if (in_array(self::APPROVAL_NOTICE, $found, true) && in_array(self::REMINDER, $found, true)
            && preg_match('/到期|快到期|截止|提前\s*'.self::NUM.'|日期|生日|合同|有效期|每(天|周|月)|定时/u', $text) !== 1) {
            $found = array_values(array_diff($found, [self::REMINDER]));
        }

        // 「只看自己店」同时会命中「看不到」，按整条数据的可见范围算，不再说成字段
        if (in_array(self::VISIBILITY, $found, true)) {
            $found = array_values(array_diff($found, [self::FIELD_VISIBILITY]));
        }

        return $found;
    }

    /**
     * 要了但这次改动没做到的，每条一句「做不到 + 怎么替代」。
     *
     * @return list<array{kind: string, text: string}>
     */
    public static function unmet(string $text, ChangeDiff $diff, Blueprint $after): array
    {
        $out = [];
        $names = [...self::names($after), ...array_merge([], ...array_column($diff->items, 'names'))];

        foreach (self::requested($text, $names) as $kind) {
            if (self::satisfied($kind, $diff, $text)) {
                continue;
            }
            // H3：审批消息平台自动发；系统里有审批、又没问「审批」节点超时，就不算没做到
            if ($kind === self::APPROVAL_NOTICE && $after->approvalFlows() !== [] && ! self::aboutApprovalTimeout($text)) {
                continue;
            }
            // H3：改完以后系统里已有开了语音输入的文字项，就算做到了（ChangeDiff 不单列这个开关）
            if ($kind === self::VOICE && self::voiceFields($after) !== []) {
                continue;
            }

            $out[] = ['kind' => $kind, 'text' => self::explain($kind, $after, $text)];
        }

        return $out;
    }

    /**
     * 系统里已有的名字：目录、单据、填写项（含明细的列）、选项、审批步骤、报表、打印。
     *
     * @return list<string>
     */
    public static function names(Blueprint $blueprint): array
    {
        $names = [];

        foreach ($blueprint->columns() as $column) {
            $names[] = (string) ($column['name'] ?? '');
        }

        foreach ($blueprint->formColumns() as $column) {
            foreach ($blueprint->fields((string) ($column['key'] ?? '')) as $field) {
                $names[] = (string) ($field['label'] ?? '');

                foreach (FieldMutator::optionLabels($field) as $option) {
                    $names[] = $option;
                }
            }
        }

        foreach ($blueprint->approvalFlows() as $flow) {
            $names[] = (string) ($flow['form_name'] ?? '');
            array_push($names, ...self::nodeNames(is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : []));
        }

        foreach ($blueprint->dataFlows() as $flow) {
            $names[] = (string) ($flow['name'] ?? '');
        }

        return array_values(array_unique(array_filter(array_map('trim', $names), static fn (string $n): bool => mb_strlen($n) >= 2)));
    }

    /** 已有的名字换成「□」，按长的先换（「派单与完工」先于「派单」） */
    private static function mask(string $text, array $names): string
    {
        $names = array_values(array_unique(array_filter(array_map(static fn ($n): string => trim((string) $n), $names), static fn (string $n): bool => mb_strlen($n) >= 2)));

        if ($names === []) {
            return $text;
        }

        usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        return strtr($text, array_fill_keys($names, '□'));
    }

    /** 有一处没被否定的说法就算要了 */
    private static function asks(string $pattern, string $text): bool
    {
        if (preg_match_all($pattern, $text, $m, PREG_OFFSET_CAPTURE) < 1) {
            return false;
        }

        foreach ($m[0] as [$hit, $offset]) {
            $before = substr($text, 0, $offset);

            if (preg_match(self::NEGATED, $before) !== 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function nodeNames(array $nodes): array
    {
        $out = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $out[] = (string) ($node['name'] ?? '');

            foreach (is_array($node['branches'] ?? null) ? $node['branches'] : [] as $branch) {
                if (is_array($branch)) {
                    $out[] = (string) ($branch['name'] ?? '');
                    array_push($out, ...self::nodeNames(is_array($branch['children'] ?? null) ? $branch['children'] : []));
                }
            }
        }

        return $out;
    }

    private static function satisfied(string $kind, ChangeDiff $diff, string $text = ''): bool
    {
        $kinds = array_column($diff->items, 'kind');

        return match ($kind) {
            // 报表（数据工厂）是真的按时汇总；但「发给我 / 推送」报表做不到（ai.scheduled-report），加了报表也不算做到
            self::SCHEDULED_STATS => ! self::wantsPush($text) && (in_array('data_flow_added', $kinds, true) || in_array('data_flow_changed', $kinds, true)),
            // 审批某一步看不到某项，平台支持，而且这次真设了
            self::FIELD_VISIBILITY => array_filter($diff->items, static fn (array $i): bool => $i['kind'] === 'node_fields' && str_contains($i['text'], '看不到')) !== [],
            // 平台没有自动分派；对话里能做的就是「单子上选了谁就派给谁」，这次真改了处理人，就不再说一遍做不到
            self::DISPATCH => in_array('node_approver', $kinds, true),
            // W3：对话里能设公式了（Ops/FormOps set_formula），这次真设上了就不再说做不到
            self::FORMULA => in_array('field_formula', $kinds, true)
                || array_filter($diff->items, static fn (array $i): bool => in_array($i['kind'], ['field_added', 'form_added'], true) && str_contains($i['text'], '自动算')) !== [],
            // 签字三种做法任一真做了：审批手写签名、打印签字栏、加了「××签字」图片项
            // R2：对话里能配单据生成规则了，这次真加上 / 改了就算做到
            self::AUTO_CREATE => in_array('doc_rule_added', $kinds, true) || in_array('doc_rule_changed', $kinds, true),
            // H3：回写原单据是生成规则的一部分，这次真配了规则就算；跨表加减（扣库存）平台做不到，配了也不算
            self::WRITE_BACK => ! self::crossAdjust($text) && (in_array('doc_rule_added', $kinds, true) || in_array('doc_rule_changed', $kinds, true)),
            // H3：这次真挂上了 AI 小工具
            self::OCR => array_filter($diff->items, static fn (array $i): bool => $i['kind'] === 'field_ai' && str_contains($i['text'], '挂上')) !== [],
            self::SIGNATURE => in_array('node_signature', $kinds, true)
                || array_filter($diff->items, static fn (array $i): bool => ($i['kind'] === 'print' || $i['kind'] === 'field_added' || $i['kind'] === 'form_added') && preg_match('/签字|签名/u', $i['text']) === 1) !== [],
            default => false,
        };
    }

    /** 做不到时怎么说（改完之后的回复、方案卡用）。$text 是用户原话，用来挑更贴切的那半句 */
    public static function explain(string $kind, Blueprint $after, string $text = ''): string
    {
        return match ($kind) {
            self::REMINDER => '到期提醒：对话里配不了，我没有加冒充提醒的填写项。平台本身能做（基础版及以上，免费版没有消息推送）：系统发布后在「基础设置 → 消息推送设置」点「新增发布通知」，提醒类型选「表单日期提醒」，选系统和这张单据，日期选截止日期这类带年月日的项，设「之前」几天（比如提前 1 天），接收人可以选单子上的成员项（比如负责人），保存后在列表里把这条提醒启用。只对启用以后新提交或重新保存的单据生效，以前的老单子要重新保存一次才会挂上提醒。'
                .(self::aboutUnhandled($text) ? '注意：日期提醒到点就发，不看单子有没有人处理；要盯还没处理的，可以在同一个地方建「自定义时间提醒」，每天固定时间提醒负责的人去看。' : ''),
            self::SMS => '发短信：平台的短信只用来发登录验证码，业务通知发不了短信，对话里也配不了。能用的是站内消息；公司有自己的微信服务号、并在「微信服务」里接上的，在「基础设置 → 消息推送设置」里给通知勾上「服务号」，就能在微信里收到。',
            self::SCHEDULED_STATS => '定时统计：新建一张要人手填的表做不到自动出数，要用统计报表（按单据数据定时汇总，排名也能做）'
                .(self::reportNames($after) !== '' ? '，系统里现在已有：'.self::reportNames($after) : '')
                .'。统计报表在对话里就能加，不用换说法：告诉我按什么统计（比如按门店看问题数、按小区看报修数）就行。'
                .(self::wantsPush($text) ? '但报表做不到定时把结果发给谁；要按时看，可以在「基础设置 → 消息推送设置」建一条「自定义时间提醒」，每月提醒您去看报表。' : ''),
            // AI 生成的系统不在「CUBE系统设置」里（overlay/vueweb/src/views/ai-system/components/form-permissions-dialog.vue），见 PlatformFacts::STUDIO_NOTES
            self::VISIBILITY => '谁能看到哪些单子：对话里设不了数据可见范围。系统发布后，到「AI 系统设置」，在这套系统的卡片上点「表单权限」调：发布时已默认每人只看自己录的（「添加并管理本人数据」）；要按门店看，就把店长改成「添加并管理本部门数据」，门店要先建成部门；区域经理和您设「添加并管理全部数据」。',
            self::FIELD_VISIBILITY => '某一项对某些人不可见：表单本身不能按人设字段可见。能做的是在审批流程里让某一步看不到这一项（审批人那一步隐藏），要这样做可以跟我说是哪一步。',
            // 建系统时 FieldNormalizer / FormulaNormalizer 会出公式（狠测 P6：「金额 = 数量 × 单价」是建出来的）；
            // 对话修改的操作（ModifyOps::ALLOWED、update_field）里没有公式，AI 生成的系统也进不了表单设计器（ai.ai-system-manual-edit）
            // W3 起对话里能设公式（Ops/FormOps set_formula）；走到这里是这次没设上
            self::FORMULA => '自动计算：这次没设上公式。对话里能设：直接说哪一项怎么算，比如「金额 = 数量 × 单价」、总金额把明细里的金额加起来、维修用时 = 完成日期减报修日期，我就给那一项配上公式（配上后它自动算、不能手填）。公式只能用这张单据上的项，别的单据上的数算不进来；要跨单据汇总合计、平均，用统计报表。拿今天的日期来算的（超期天数、还剩几天、是否超期）单子上的公式只在保存时算一次、之后不再变，所以不做成公式，要用到期预警报表按每天的日期算。',
            self::LOCATION => '定位：平台没有定位控件，拿不到手机的位置和经纬度，对话里也加不了。能做的：加一个写具体位置的文字项（填区域、楼层、设备号），再配一张现场照片，靠照片证明人在现场。',
            self::SIGNATURE => '签字：单据上没有手写签名控件。能做的有三种，说一声我就改：① 要审批的单据，在审批那一步开手写签名，签名留在审批记录里；② 打印模板底下加签字栏，打出来手签；③ 加一个签字的图片项，签在纸上拍照传上来。',
            // 「数据校验 → 字段唯一」只在表单设计器表头里，AI 生成的系统进不去；ai-service 蓝图也没有校验规则
            self::UNIQUE => '不能重复录入：AI 生成的系统里设不了「不能重复」的校验，对话里也加不了（这个规则只在表单设计器里，AI 生成的系统进不去）。能做的：单号让系统自动编号，不靠人填；批量导入时选「查重字段」，重复的会跳过或更新。',
            self::VALIDATE => '填错了就拦住：AI 生成的系统里设不了格式校验，对话里也加不了（校验规则只在表单设计器里，AI 生成的系统进不去）。能做的：能选的改成选项，不让手打；必须填的设成必填；在这一项的填写说明里写清楚格式，比如「11 位手机号」。这些我都可以直接改。',
            self::DISPATCH => '自动派单：平台没有按时间或轮流自动分配的功能，对话里也做不了。能做的是让单子上选的人来处理：在单据里放一个「处理人」，审批那一步的处理人设成「单子上填的处理人」，谁被选中就派给谁。要这样做可以跟我说。',
            // message.qr-fill、form.public-fill、tools.survey-to-form
            // R2：能做了（平台「生成规则」，对话里配）；走到这里是这次没配上（多半是没说清从哪张单生成哪张单）
            self::AUTO_CREATE => self::autoCreateUnready($after, $text) ?? '「'.(self::clause(self::AUTO_CREATE, $text, self::names($after)) ?? '流程走完自动生成另一张单').'」：这次还没配上自动生成。这个能做：告诉我从哪张单生成哪张单、什么时候生成（比如「整改单审批通过后自动生成复查单，只有整改状态是已完成的才生成，把门店名称带过去」），我就配上，发布时一起写进平台的「生成规则」。要审批的单据能在审批结束后自动生成；不走审批的单据会在列表上勾选后点「生成」。',
            self::MIGRATE => '老数据搬到另一张单：这版方案做不到。挪走的项在原来单据的老记录里只能查看，不会自动搬过去，新单据从现在起填。',
            self::PHONE => '自动打电话通知：平台没有打电话 / 语音外呼的能力，对话里也配不了。能用的是站内消息：在「基础设置 → 消息推送设置」给这张单据建一条通知（比如审批通过时通知相关的人）；公司接了微信服务号的，可以勾上「服务号」在微信里收到。要打给客户的，只能由经办人看到通知后自己打。',
            self::DEVICE => '连电子秤 / 设备自动读数：平台没有接硬件的能力，读不到秤、地磅、传感器的数，对话里也配不了。能做的：读数由人填进单据（数量项设成必填），再加一张读数照片项拍下秤上的显示，留个凭证。',
            self::SCAN => self::scanExplain($text),
            self::WRITE_BACK => self::crossAdjust($text)
                ? '跨表加减（比如出库后自动扣库存、累计数量）：平台做不到，对话里也配不了。能做的：入库、出库各记一张流水单，用统计报表按物料汇总「入库合计 − 出库合计」看当前库存。'.(preg_match('/回写|写回|反写|原单|来源/u', $text) === 1 ? '把状态、日期这类写回原单据倒是能做（生成规则里的回写），可以跟我说。' : '')
                : '回写原单据：这次还没配上。这个能做（基础版及以上）：在生成规则里加回写——告诉我从哪张单生成哪张单，以及生成 / 审批通过 / 被退回时把来源单据的哪一项写成什么（固定值如「已下发」、目标单据上的某一项、当前时间、生成了几张），我就配上。来源单据要走审批；被回写的项会改成只读，由系统写、不让人手改。',
            self::APPROVAL_NOTICE => self::approvalNoticeText(),
            self::VOICE => '语音输入：这次还没开上。对话里能开：告诉我哪一项开语音输入（只能是单行或多行文字项，比如「给整改说明开语音输入」），我就开上，同步到系统后电脑端网页填表时这一项下面会有「语音输入」按钮。日期、数字、下拉这类项开不了；手机端表单暂时没有这个按钮（可以用手机输入法自带的语音）。',
            self::OCR => \App\Domain\Generation\ExtFacts::say('拍照识别（证书、铭牌等）：这次还没挂上。这个能做：先到「基础设置 → AI小工具设置」从模板建好并发布识别小工具（特种作业证书、设备铭牌、图片智能提取等），再跟我说「给某张单的照片项挂上证书识别，识别出来填到证书编号、有效期」，我在对话里挂上。电脑端网页表单可用，手机端暂时没有识别按钮；识别结果要人核对；发票、营业执照、身份证的专用识别模板没开通，可以用「图片智能提取」代替。'),
            default => '',
        };
    }

    /**
     * R2：规则加上了，但目标单据有必填项生成时填不了（不替客户放宽必填）→ 说清缺哪几项、怎么补。没有这种规则返回 null。
     */
    private static function autoCreateUnready(Blueprint $after, string $text): ?string
    {
        $unready = array_values(array_filter(\App\Domain\Generation\DocRules\DocRules::all($after), static fn (array $r): bool => is_array($r['missing'] ?? null) && $r['missing'] !== []));
        if ($unready === []) {
            return null;
        }
        $clause = self::clause(self::AUTO_CREATE, $text, self::names($after));
        $rule = \App\Domain\Generation\DocRules\DocRules::normalize($after, $unready[0]);
        if ($clause !== null) {
            $forms = [];
            foreach ($after->formColumns() as $c) {
                $forms[(string) $c['key']] = (string) ($c['name'] ?? '');
            }
            [$from, $to] = \App\Domain\Generation\DocRules\DocRuleSaid::ends($clause, $forms);
            foreach ($unready as $r) {
                if (($from === null || $r['source'] === $from) && ($to === null || $r['target'] === $to)) {
                    $rule = \App\Domain\Generation\DocRules\DocRules::normalize($after, $r);
                    break;
                }
            }
        }

        return ($clause !== null ? '「'.$clause.'」：' : '').\App\Domain\Generation\DocRules\DocRules::missingText($after, $rule).'。';
    }

    /**
     * 这段话里要这项能力的那一小句原话（「整改完了自动生成复查单」）；没有返回 null。
     *
     * @param  list<string>  $names  系统里已有的名字，先抹掉再认（同 requested）
     */
    public static function clause(string $kind, string $text, array $names = []): ?string
    {
        $pattern = self::PATTERNS[$kind] ?? null;
        if ($pattern === null) {
            return null;
        }

        foreach (preg_split('/[，,。；;！!？?\n]+/u', $text) ?: [] as $clause) {
            $clause = trim($clause);
            if ($clause !== '' && self::asks($pattern, self::mask($clause, $names))) {
                return mb_substr($clause, 0, 40);
            }
        }
        // 复测 F17：不带「自动」的生成说法，条件常在前一小句（「…不合格的，回头给开一张返工单」）——整句认、引整句
        if ($kind === self::AUTO_CREATE) {
            foreach (preg_split('/[。；;！!？?\n]+/u', $text) ?: [] as $sentence) {
                $sentence = trim($sentence);
                if ($sentence !== '' && \App\Domain\Generation\DocRules\RuleTrigger::says(self::mask($sentence, $names))) {
                    return mb_substr($sentence, 0, 40);
                }
            }
        }

        return null;
    }

    /** H3：要的是「扫码看」（看某条记录的详情 / 证书 / 设备清单），不是「扫码填」 */
    public static function scanToView(string $text): bool
    {
        if (preg_match('/扫[^，。；]{0,8}(看|查看|查询|查|获取|显示|调出)|(查看|看)[^，。；]{0,6}(详情|证书|清单|档案)[^，。；]{0,6}扫/u', $text) === 1) {
            return true;
        }

        return preg_match('/扫[^，。；]{0,10}(详情|详细|清单|证书|档案|履历|台账|参数|铭牌)/u', $text) === 1 && ! self::scanToFill($text);
    }

    /** H3：要的是「扫码填」（报修、登记、巡检、填单） */
    public static function scanToFill(string $text): bool
    {
        return preg_match('/扫[^，。；]{0,8}(填|报|登记|录入|提交|签到|打卡|巡检|点检|申请|下单)/u', $text) === 1;
    }

    /** 扫码：分「扫码看」和「扫码填」两种说（kb message.qr-asset / message.qr-fill） */
    public static function scanExplain(string $text): string
    {
        $fill = '扫码填报：字段本身不能扫码录入，对话里也配不了二维码。平台能做：单据发布后进「基础设置 → 二维码设置」，新建「入口码」，扫码行为选「表单编辑」，关联这张单据，下载打印贴到现场，员工扫码登录后直接填。没有账号的人（业主、客户）扫这个码填不了，要用「问卷管理」做公开问卷，问卷收到的内容不会自动进这套系统。';
        if (! self::scanToView($text)) {
            return $fill;
        }

        return self::scanViewText().(self::scanToFill($text) ? ' '.$fill : '');
    }

    public static function scanViewText(): string
    {
        return '扫码看详情（证书、设备清单、档案）：能做，但对话里建不了码。系统发布后进「基础设置 → 二维码设置」，点「+ 新建配置」，选「入口码」、扫码行为选「查看数据」，选这张单据，再勾选要出码的记录（一条一个码，一物一码），保存后可以批量下载或直接打印贴到设备、证书上。扫码的人要登录本企业账号，并且有权看这条记录（权限在「AI 系统设置」的「表单权限」里调），外部人员扫了看不了；以后新增的记录不会自动出码，要回来再勾上。要打印单据时带码，可以建「字段码」放进打印模板。';
    }

    /** H3：开了语音输入的文字项（specialSettings.voiceInput，与设计器同一个键） */
    public static function voiceFields(Blueprint $bp): array
    {
        $out = [];
        foreach ($bp->formColumns() as $column) {
            foreach ($bp->fields((string) ($column['key'] ?? '')) as $field) {
                if (($field['specialSettings']['voiceInput'] ?? false) === true) {
                    $out[] = (string) ($field['label'] ?? '');
                }
            }
        }

        return $out;
    }

    /** H3：语音输入怎么说（kb ai.voice-input / form.voice-input；H1 起对话里能开） */
    public static function voiceText(): string
    {
        return '语音输入：能做，在对话里跟我说就能开（只限单行、多行文字项，比如「给整改说明开语音输入」），同步到系统后，在电脑端网页填表时点这一项下面的「语音输入」，说话转成文字接在后面。日期、数字、下拉这类项开不了；手机端表单暂时没有这个按钮（可以用手机输入法自带的语音）。要企业超管先开「外部 AI 授权」，按说话分钟扣点数；平台的语音识别服务还没配置时，点按钮会提示暂未开通。';
    }

    /** H3：跨表加减（扣库存、累计数量） */
    public static function crossAdjust(string $text): bool
    {
        return preg_match('/库存|(加|减|扣)到[^，。；]{0,6}(表|单)|累加|累计[^，。；]{0,4}(到|进)/u', $text) === 1;
    }

    /** H3：问的是「审批」节点超时提醒 */
    public static function aboutApprovalTimeout(string $text): bool
    {
        return preg_match('/超时|超过[^，。；]{0,6}(天|小时)|时限|几天(没|不)批|一直没批|没人批/u', $text) === 1;
    }

    /** H3：审批消息怎么说（G7 起：kb approval.notify / approval.timeout） */
    public static function approvalNoticeText(): string
    {
        return '审批消息：不用配，流程启用后平台自动发站内信——轮到谁审批就通知谁，通过、驳回、退回、催办会通知相关的人（驳回带上审批意见）；企业接了微信服务号、本人也绑定过的，同时在微信里收到。「告知确认」「下发办理」这两种节点可以设限时，超时提醒或升级给指定的人；「审批」节点本身没有超时提醒，要催可以由发起人在「我发起的」里点提醒。审批不发短信和邮件。';
    }

    /** 要把统计结果按时发给谁（推送），不只是能看 */
    public static function wantsPush(string $text): bool
    {
        return preg_match('/(发|推|送)(给|到)(我|老板|领导|经理|大家|他们|她们)|(发|推|送)[^，。；]{0,4}(微信|手机|邮箱|群)|推送/u', $text) === 1;
    }

    /** 说的是「没人处理 / 超时」这种看状态的提醒 */
    public static function aboutUnhandled(string $text): bool
    {
        return preg_match('/没人(派|管|处理|批|接|理)|没(派|处理|办|批|接)的|超时|超过[^，。；]{0,6}(天|小时)[^，。；]{0,6}(没|还没|未)|一直没/u', $text) === 1;
    }

    private static function reportNames(Blueprint $after): string
    {
        $names = array_values(array_filter(array_map(static fn (array $f): string => (string) ($f['name'] ?? ''), $after->dataFlows())));

        return $names === [] ? '' : '「'.implode('」「', array_slice($names, 0, 4)).'」';
    }
}
