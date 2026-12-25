<?php

namespace App\Domain\Generation\Chat;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\CapabilityGaps;
use App\Domain\Generation\Modify\ChangeDiff;

/**
 * 客户问「能不能做 X」（扫码报修、短信提醒、定时统计、按角色看数据、自动派单……）时的白话回答。
 *
 * 狠测 2026-12-17 P10：「业主能不能自己扫个码就报修？超过一天没人派的单子给我发个短信提醒」被当成要出方案，
 * 模型交了一个空操作，驳回两轮后整轮失败，客户一个字的答复都没收到。现在：
 *  - IntentRouter 先认出这是在问平台能力，不交给模型分类、不出方案（isQuestion）；
 *  - 这里按 CapabilityGaps 认出的能力，逐条说「能做到哪一步 → 哪点做不到 → 在哪设 / 怎么替代」，不调模型，不会失败；
 *  - 改动或方案那一步失败了、而话里问的是这类能力：ChatService 也用这里的话兜底，不让客户只看到「没做对」。
 *
 * 说法以教程资料库为准（resources/guide/kb：message.qr-fill、message.qr-asset、message.qr-field-print、form.write-back、approval.notify、form.ocr、form.public-fill、tools.survey-to-form、
 * message.date-remind、message.timed-message、message.sms-notice、approval.timeout、integration.scheduled-jobs、
 * datafactory.realtime、data.publish-form、data.dashboard-scope、form.field-permission、form.formula-basic），
 * 入口名都是界面上真有的（PlatformFacts::STUDIO_OVERRIDES / STUDIO_ENTRANCES）。资料库改了这里跟着改。
 */
final class CapabilityAnswer
{
    /**
     * 真在问的问法：……吗、问号、行不行、有没有办法、支不支持、怎么弄。
     * 光是句首「能不能 / 可不可以」不算（「可不可以自动算天数」「能不能让他们只能选」是客气的要求，照常去改）。
     */
    private const ASKING = '/((吗|嘛)\s*[？?]?\s*($|[，,。；;？?！!\s]|还有|另外)|[？?]|行不行|有没有(办法|功能|这个功能)|支不支持|支持不支持|怎么(弄|设置|设|做|搞|实现|配)|咋(弄|整|做|搞))/u';

    /** 模型说成「已经替他配好了」：能力问答里不许，换成核实过的说法 */
    private const CLAIMS_DONE = '/(已(经)?(帮您|帮你|给您|给你|替您)?(加|设|配|开|改|做|添|建)(好|上|了)|设置好了|配好了|加好了|弄好了|搞定)/u';

    /** 明确在改结构的说法：话里有这些就不当成「只是问」，照常去改（修改那一步会照实说做不到的部分） */
    private const EDIT_WORDS = '/改成|改为|换成|重命名|改名|改叫|删掉|删除|去掉|移到|放到|挪到|必填|选填|默认值|加一个字段|加个字段|新增字段|只能选|下拉/u';

    /** 对话里就能替他改的（其余要发布后去平台配，或者做不到） */
    private const DOABLE_HERE = [CapabilityGaps::SCHEDULED_STATS, CapabilityGaps::FIELD_VISIBILITY, CapabilityGaps::DISPATCH, CapabilityGaps::FORMULA, CapabilityGaps::SIGNATURE, CapabilityGaps::AUTO_CREATE, CapabilityGaps::WRITE_BACK, CapabilityGaps::OCR, CapabilityGaps::VOICE];

    /**
     * 这句话问的平台能力（已有的名字先抹掉，见 CapabilityGaps::requested）。
     *
     * @param  Blueprint|list<string>|null  $known  当前蓝图，或已有的名字（IntentRouter 手里只有 known_names）
     * @return list<string>
     */
    public static function topics(string $text, Blueprint|array|null $known = null): array
    {
        return CapabilityGaps::requested($text, $known instanceof Blueprint ? CapabilityGaps::names($known) : ($known ?? []));
    }

    /**
     * 是在问平台能不能做某件事：有问法、问的是平台能力、没有同时在改结构。
     * 「能不能让他们只能选」「把金额改成必填，到期了提醒我」不算，照常去改。
     *
     * @param  Blueprint|list<string>|null  $known
     */
    public static function isQuestion(string $text, Blueprint|array|null $known = null): bool
    {
        $text = trim($text);

        if ($text === '' || mb_strlen($text) > 160) {
            return false;
        }

        if (preg_match(self::ASKING, $text) !== 1 || preg_match(self::EDIT_WORDS, $text) === 1) {
            return false;
        }

        return self::topics($text, $known) !== [];
    }

    /** 回答里说已经替他配好了（问答这一轮什么都没改） */
    public static function claimsDone(string $reply): bool
    {
        return preg_match(self::CLAIMS_DONE, $reply) === 1;
    }

    /**
     * 一段白话回答。没认出能力时返回 ''（调用方用别的说法）。
     *
     * @param  bool  $failedEdit  改动那一步没做成、拿这里兜底：开头先说系统没变
     */
    public static function reply(string $text, ?Blueprint $blueprint = null, bool $failedEdit = false): string
    {
        $topics = self::topics($text, $blueprint);

        if ($topics === []) {
            return '';
        }

        $form = $blueprint !== null ? self::formIn($text, $blueprint) : '';
        $lines = [];

        foreach ($topics as $i => $kind) {
            $line = self::line($kind, $text, $form, $blueprint);

            if ($line !== '') {
                $lines[] = (count($topics) > 1 ? ($i + 1).'. ' : '').$line;
            }
        }

        if ($lines === []) {
            return '';
        }

        $head = $failedEdit
            ? '这次没改成，系统里没有任何改动。您要的这几样，能做到哪一步我照实说：'
            : '能做到哪一步、哪点做不到，我照实说：';

        return $head."\n".implode("\n", $lines).self::offer($topics);
    }

    private static function line(string $kind, string $text, string $form, ?Blueprint $blueprint): string
    {
        $the = $form !== '' ? '「'.$form.'」' : '这张单子';
        $external = preg_match('/业主|客户|顾客|住户|访客|外面的人|外部|游客|家长|患者|病人|学员|供应商/u', $text) === 1;

        return match ($kind) {
            CapabilityGaps::SCAN => CapabilityGaps::scanToView($text)
                ? CapabilityGaps::scanViewText().(CapabilityGaps::scanToFill($text) ? "\n".self::scanFill($external, $the) : '')
                : self::scanFill($external, $the),
            CapabilityGaps::REMINDER => '提醒：平台能做（基础版及以上，免费版没有消息推送），但不在对话里配。系统发布后到「基础设置 → 消息推送设置」点「新增发布通知」，提醒类型选「表单日期提醒」，选'.$the.'和里面的一个日期（单子上要有带年月日的日期项，比如报修日期、截止日期），设「之前」或「之后」几天，接收人可以选单子上的成员项（比如负责人）或指定的人，保存后在列表里把这条提醒启用。只对启用以后新提交或重新保存的单子生效，以前的老单子要重新保存一次才会挂上。'
                .(CapabilityGaps::aboutUnhandled($text)
                    ? '注意：它到点就发，不会看单子有没有人派、有没有人处理；审批的待办平台会自动发站内信，但「审批」节点本身没有超时提醒（「告知确认」「下发办理」节点才能设限时）。要盯还没处理的，可以在同一个地方建一条「自定义时间提醒」，每天固定时间提醒负责派单的人去看还没处理的单子。'
                    : ''),
            CapabilityGaps::SMS => '短信：做不到。平台的短信只用来发登录验证码，业务提醒发不了短信。能收到提醒的是站内消息；公司有自己的微信服务号、并在「微信服务」里接上的，在「消息推送设置」里给这条提醒勾上「服务号」，就能在微信里收到。',
            CapabilityGaps::SCHEDULED_STATS => '定时统计：统计和排名能做，用统计报表（比如按门店、按小区数条数，按等级和部门两项一起分开看，算合计、平均、占比、超期率，按月 / 季度看趋势，到期预警），在对话里跟我说就能加或改'
                .(self::reports($blueprint) !== '' ? '（系统里现在已有：'.self::reports($blueprint).'）' : '')
                .'；数据按设定的时间自动更新，不是填完马上变。做不到的是定时把结果发给谁：报表要看的时候打开看。要按时提醒，可以在「基础设置 → 消息推送设置」建一条「自定义时间提醒」，每月提醒您去看报表。',
            CapabilityGaps::VISIBILITY => '按人、按角色看不同的数据：能做，但不在对话里设。系统发布后到「AI 系统设置」，在这套系统的卡片上点「表单权限」：发布时已默认每人只看自己录的（「添加并管理本人数据」）；主管设「添加并管理本部门数据」（人要先挂在对应部门下），老板设「添加并管理全部数据」。驾驶舱和看板不按这个分，能看的人看到的是全部数据的统计。',
            CapabilityGaps::FIELD_VISIBILITY => '某一项不让某些人看：单子本身不能按人隐藏某一项。单子要审批的话，审批每一步能填、只能看、看不到哪几项，可以直接跟我说（比如「复查那一步看不到费用」），我在对话里就能改。谁能看到哪些单子，到「AI 系统设置」的系统卡片上点「表单权限」设。',
            CapabilityGaps::FORMULA => '自动算：能做。建系统时 AI 会给能算的项带上公式；系统建好以后也可以直接跟我说哪一项怎么算（比如「金额 = 数量 × 单价」、总金额把明细里的金额加起来、维修用时 = 完成日期减报修日期），我在对话里给它配上公式。公式只能用这张单子上的项；要跨单子汇总合计、平均，用统计报表。拿今天的日期来算的（超期天数、还剩几天、是否超期）单子上的公式只在保存时算一次、之后不再变，做成到期预警报表按每天的日期算。',
            CapabilityGaps::LOCATION => '定位：平台没有定位控件，拿不到手机位置和经纬度。能做的：加一个写具体位置的文字项，再配现场照片。',
            CapabilityGaps::SIGNATURE => '签字：单子上没有手写签名控件。能做的：审批那一步开手写签名（签名留在审批记录里）；打印模板加签字栏，打出来手签；或者加一个签字的图片项拍照上传。这几样都能在对话里改。',
            CapabilityGaps::UNIQUE => '不许重复录：AI 生成的系统里设不了「不能重复」的校验（这个规则只在表单设计器里，AI 生成的系统进不去）。能做的：单号让系统自动编号，不靠人填；批量导入时选「查重字段」，重复的会跳过或更新。',
            CapabilityGaps::VALIDATE => '填错了就拦住：AI 生成的系统里设不了格式校验。能做的：能选的改成选项，不让手打；必须填的设成必填；在这一项的填写说明里写清楚格式，比如「11 位手机号」。这些我都可以直接改。',
            // R2：对话里能配了（set_doc_rule），发布时写进平台的「生成规则」
            CapabilityGaps::AUTO_CREATE => '一张单做完自动生成另一张：能做，在对话里跟我说就能配（比如「整改单审批通过后自动生成复查单，只有整改状态是已完成的才生成，把门店名称带过去」），同名的项会自动带过去，发布时一起写进平台的「生成规则」。要审批的单据能在审批结束后自动生成（也可以设成被退回时生成）；不走审批的单据做成在列表上勾选后点「生成」。规则启用前已经走完的单子不会补生成。'
                .self::docRules($blueprint),
            // H3：回写 / 审批消息 / 拍照识别（kb form.write-back、approval.notify、approval.timeout、form.ocr、ai.bind-tool）
            CapabilityGaps::WRITE_BACK => (CapabilityGaps::crossAdjust($text) && preg_match('/回写|写回|反写|原单|来源|状态/u', $text) !== 1
                ? ''
                : '回写到原单据：能做（基础版及以上），在对话里跟我说就能配。它是生成规则的一部分：要审批的单据审批结束时生成下一张单，在生成、审批通过或被退回时，可以把来源单据（以及更上游的单据）上的某一项写成固定值（比如「已下发」「已完成」）、目标单据上的某一项、当前时间，或生成了几张。来源单据要走审批；被回写的项会改成只读，由系统来写。')
                .(CapabilityGaps::crossAdjust($text) ? '跨表加减做不到：比如出库后自动扣库存、把数量累加到另一张表，平台没有这种加减；能做的是入库、出库各记流水，用统计报表按物料汇总「入库合计 − 出库合计」看当前库存。' : ''),
            CapabilityGaps::APPROVAL_NOTICE => CapabilityGaps::approvalNoticeText(),
            CapabilityGaps::VOICE => CapabilityGaps::voiceText(),
            CapabilityGaps::OCR => \App\Domain\Generation\ExtFacts::say('拍照识别（证书、铭牌、表格照片等）：能做，用 AI 小工具。先到「基础设置 → AI小工具设置」从模板建好并发布识别小工具（特种作业证书、设备铭牌、图片智能提取、表格照片转明细等），再跟我说「给'.$the.'的照片项挂上证书识别，识别出来填到证书编号、有效期」，我在对话里挂上，同步到系统后生效。电脑端网页表单可用，手机端暂时没有识别按钮；识别结果要人核对；每识别一次扣点数；发票、营业执照、身份证的专用识别模板没开通，可以用「图片智能提取」代替。'),
            CapabilityGaps::MIGRATE => '把老数据搬到另一张单：对话里做不到。挪走一项时老数据不会自动搬过去，留在原来单据的老记录里只能查看，新单据从现在起填。',
            CapabilityGaps::DISPATCH => '自动派单：平台没有按时间、按区域或轮流自动分配的功能。能做的是「谁被选中就派给谁」：单子上放一个选人的处理人（比如维修师傅），审批那一步的处理人设成单子上选的那个人，这个在对话里就能改。',
            default => '',
        };
    }

    /** 扫码填（原来的两种说法：外部人员 / 本公司员工） */
    private static function scanFill(bool $external, string $the): string
    {
        return $external
            ? '扫码自己报：没有账号的人（业主、客户）扫码填不了这套系统的单子。平台能做的是在「问卷管理」里做一份报修问卷，发布后把链接或二维码贴出去，不用登录就能填；但问卷收到的内容不会自动进这套系统，要有人照着录进'.$the.'。公司自己的员工可以扫码填：系统发布后到「基础设置 → 二维码设置」点「+ 新建配置」，选「入口码」、扫码行为选「表单编辑」，关联'.$the.'，下载打印贴到现场，扫码登录后直接填。'
            : '扫码填单：能做，但不在对话里配。系统发布后到「基础设置 → 二维码设置」点「+ 新建配置」，选「入口码」、扫码行为选「表单编辑」，关联'.$the.'，下载打印贴到现场，员工扫码登录后直接填。扫码只是打开填写页，单子上的项不能靠扫码自动填进去；没有账号的人扫这个码填不了，要用「问卷管理」做公开问卷。';
    }

    /** 对话里能当场改的只有一样时，带一句「可以吗？」，他回「可以」就按这个改（IntentRouter::ourGuess） */
    private static function offer(array $topics): string
    {
        $doable = array_values(array_intersect($topics, self::DOABLE_HERE));

        if (count($doable) !== 1) {
            return $doable === [] ? '' : "\n上面说在对话里就能改的，您说一声我就改。";
        }

        return "\n".match ($doable[0]) {
            CapabilityGaps::SCHEDULED_STATS => '要的话告诉我按什么分开看、算哪几个数，我现在就给您加上这张统计报表，可以吗？',
            CapabilityGaps::FIELD_VISIBILITY => '要的话告诉我是哪一步、哪一项，我现在就改，可以吗？',
            CapabilityGaps::AUTO_CREATE => '要的话告诉我从哪张单生成哪张单、什么时候生成，我现在就配上，可以吗？',
            CapabilityGaps::WRITE_BACK => '要的话告诉我从哪张单生成哪张单、什么时候把原单据的哪一项写成什么，我现在就配上，可以吗？',
            CapabilityGaps::VOICE => '要的话告诉我哪几项开语音输入，我现在就开上，可以吗？',
            CapabilityGaps::OCR => \App\Domain\Generation\ExtWords::of('识别小工具发布好以后，告诉我挂在哪一项、识别出来填到哪几项，我就挂上，可以吗？'),
            default => '要的话我现在就把处理人改成单子上选的那个人，可以吗？',
        };
    }

    /**
     * 回答问题时给模型看的「这套系统现在的样子」：话里提到的单子（没提到且单子不多时给全部）有哪些项、明细每行填什么、
     * 审批每一步谁处理、能填哪几项。狠测 P6：只给了目录，模型说「没有用料明细」「师傅那一步能填」，两句都说反了。
     */
    public static function systemFacts(Blueprint $blueprint, string $text, int $limit = 3): string
    {
        $columns = $blueprint->formColumns();
        $named = array_values(array_filter($columns, static fn (array $c): bool => self::mentions($text, trim((string) ($c['name'] ?? '')))));
        $pick = $named !== [] ? $named : (count($columns) <= $limit ? $columns : []);
        $out = [];

        foreach (array_slice($pick, 0, $limit) as $column) {
            $key = (string) ($column['key'] ?? '');
            $name = trim((string) ($column['name'] ?? ''));
            $fields = $blueprint->fields($key);
            $labels = array_column(array_map(static fn (array $f): array => ['id' => (string) ($f['id'] ?? ''), 'label' => (string) ($f['label'] ?? '')], $fields), 'label', 'id');
            $top = [];

            foreach ($fields as $field) {
                if ((string) ($field['parentId'] ?? '') !== '') {
                    continue;
                }
                $label = (string) ($field['label'] ?? '');

                if (($field['type'] ?? '') === 'subform') {
                    $children = array_map(static fn (array $c): string => (string) ($c['label'] ?? ''), array_filter($fields, static fn (array $c): bool => (string) ($c['parentId'] ?? '') === (string) ($field['id'] ?? '')));
                    $label = '明细「'.$label.'」（每行填：'.implode('、', $children).'）';
                } elseif (($field['readonly'] ?? false) === true) {
                    $label .= '（只读）';
                }
                $top[] = $label;
            }

            $line = '- 「'.$name.'」要填：'.($top === [] ? '还没有填写项' : implode('、', $top));
            $flow = ChangeDiff::flowOf($blueprint, $key);
            $nodes = is_array($flow['flow']['nodes'] ?? null) ? $flow['flow']['nodes'] : [];

            if ($nodes !== []) {
                $steps = [];
                foreach ($nodes as $node) {
                    if (! is_array($node) || ($node['type'] ?? '') !== 'approval') {
                        continue;
                    }
                    $editable = [];
                    foreach (is_array($node['fields'] ?? null) ? $node['fields'] : [] as $perm) {
                        if (is_array($perm) && ($perm['visibility'] ?? '') === 'editable') {
                            $editable[] = (string) ($perm['label'] ?? $labels[(string) ($perm['fieldId'] ?? '')] ?? '');
                        }
                    }
                    $steps[] = ChangeDiff::chain([$node]).'，这一步'.($editable === [] ? '不能填任何项' : '能填：'.implode('、', array_filter($editable)));
                }
                if ($steps !== []) {
                    $line .= "\n  审批：".implode('；', $steps);
                }
            }

            $out[] = $line;
        }

        return $out === [] ? '' : implode("\n", $out);
    }

    /** 系统里已有的自动生成单据（R2），回答时一并说 */
    private static function docRules(?Blueprint $blueprint): string
    {
        if ($blueprint === null) {
            return '';
        }
        $lines = array_map(
            static fn (array $r): string => \App\Domain\Generation\DocRules\DocRules::describe($blueprint, \App\Domain\Generation\DocRules\DocRules::normalize($blueprint, $r), false),
            array_slice(\App\Domain\Generation\DocRules\DocRules::all($blueprint), 0, 5),
        );

        return $lines === [] ? '' : '系统里现在已配：'.implode('', $lines);
    }

    private static function mentions(string $text, string $name): bool
    {
        if ($name === '') {
            return false;
        }
        if (str_contains($text, $name)) {
            return true;
        }
        $core = (string) preg_replace('/(单|表|记录|登记|管理|档案|台账|清单)$/u', '', $name);

        return mb_strlen($core) >= 2 && str_contains($text, mb_substr($core, 0, 2));
    }

    /** 话里提到的那张单子（全名，或名字里两个字以上的一段） */
    private static function formIn(string $text, Blueprint $blueprint): string
    {
        $forms = array_values(array_filter(array_map(static fn (array $c): string => trim((string) ($c['name'] ?? '')), $blueprint->formColumns())));

        foreach ($forms as $form) {
            if ($form !== '' && str_contains($text, $form)) {
                return $form;
            }
        }

        foreach ($forms as $form) {
            if (self::mentions($text, $form)) {
                return $form;
            }
        }

        return '';
    }

    private static function reports(?Blueprint $blueprint): string
    {
        if ($blueprint === null) {
            return '';
        }

        $names = array_values(array_filter(array_map(static fn (array $f): string => (string) ($f['name'] ?? ''), $blueprint->dataFlows())));

        return $names === [] ? '' : '「'.implode('」「', array_slice($names, 0, 3)).'」';
    }
}
