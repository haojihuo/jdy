<?php

namespace App\Domain\Expert;

use App\Domain\Generation\ExtFacts;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 平台能力说明（product/41 第 5.1、5.4 节）：唯一来源是教程资料库 resources/guide/kb/*.json（17 类、约 600 条，
 * 每条写了能做 / 做不到 / 替代办法 / 适用版本）。AI 搭建、修改、出方案、回答问题都从这里取，不再各写一套。
 *
 * 这里只做两件事：
 *   1. 挑条目：常用的一小组每次都带（CORE，只是挑哪几条，内容照资料库原文）；其余按用户这句话检索；
 *   2. 排版：一条压成一行「能做什么 / 做不到什么 / 替代办法 / 版本 / 在哪设」。
 *
 * 资料库是教程问答用的，写的是「人在平台上怎么点」。AI 工作台还多一层事实：AI 生成的系统由 AI 托管，
 * 有几样入口和普通系统不一样（STUDIO_NOTES，每条注明代码出处），以及 AI 对话里能直接替用户改的只有
 * ModifyOps::ALLOWED 那些；其余平台能力要用户发布后自己去配，AI 只能如实说明并指路。
 */
final class PlatformFacts
{
    /** 搭建和修改时最常被问到、也最容易说错的几条：每次都带上（内容仍以资料库为准） */
    public const CORE = [
        'message.date-remind',
        'message.submit-remind',
        'message.timed-message',
        'message.email-notice',
        'approval.timeout',
        'approval.notify',
        'data.publish-form',
        'form.field-permission',
        'data.view-only',
        'data.dashboard-scope',
        'datafactory.realtime',
        'integration.scheduled-jobs',
        'integration.inventory-auto',
        'report.alert-color',
        'ai.scheduled-report',
        'ai.ai-approver',
        'ai.modify-dashboard',
    ];

    /** 和「搭系统 / 改系统」无关的分类：套餐账单、应用市场、服务商、平台后台、官网。用户问到时不检索它们 */
    private const OFF_TOPIC_MODULES = ['billing', 'market', 'partner', 'platform', 'website'];

    /**
     * 用户的口语 → 资料库条目。资料库的关键词是书面说法（「日期提醒」），用户说的是「快到期了提前一天告诉我」。
     * 这里只负责把话对到条目上，条目内容一个字不改。
     */
    private const HINTS = [
        '/到期|过期|快到|提前.{0,6}(提醒|告诉|通知|说)|(提醒|通知).{0,4}(日期|那天|当天)/u' => ['message.date-remind', 'integration.scheduled-jobs'],
        '/提交.{0,6}(通知|提醒|告诉)|有人(交|提交|填)/u' => ['message.submit-remind'],
        '/超时|催办|催一下|没人批|一直没批/u' => ['approval.timeout', 'approval.urge'],
        '/审批.{0,6}(通知|提醒|消息)|(通知|提醒).{0,6}审批/u' => ['approval.notify'],
        '/只看(自己|本)|只能看(自己|本)|看不到别|别的(店|人|部门).{0,4}看不到|看不到.{0,4}别的|数据隔离|可见范围|按(店|门店|部门).{0,4}看/u' => ['data.publish-form', 'data.dashboard-scope'],
        '/权限/u' => ['data.publish-form', 'form.field-permission'],
        '/(看不到|不让.{0,6}看|别让.{0,6}看|看不见|隐藏).{0,12}(费用|价格|进价|成本|金额|工资|这一项|这项|字段)|(费用|价格|进价|成本|金额|工资).{0,8}(看不到|不让.{0,4}看|别让.{0,4}看|看不见)/u' => ['form.field-permission'],
        '/只.{0,2}看.{0,2}不.{0,2}改|只读/u' => ['data.view-only'],
        '/每(个)?(月|周|天|日)|定时|自动(出|统计|汇总|算)|出个数|排名|排行/u' => ['integration.scheduled-jobs', 'datafactory.realtime', 'report.by-period'],
        '/实时|马上(更新|变)|立刻(更新|变)/u' => ['datafactory.realtime'],
        '/扣库存|库存.{0,4}(自动|实时)|自动.{0,4}库存/u' => ['integration.inventory-auto', 'scenario.jxc'],
        '/短信/u' => ['message.sms-notice'],
        '/邮件|邮箱|钉钉|企业微信|企微|飞书/u' => ['message.email-notice'],
        '/群发|发通知|发公告|通知(大家|全员|员工)/u' => ['message.push-task'],
        '/变色|标红|预警|超过.{0,6}(提醒|告诉)/u' => ['report.alert-color'],
        '/周报|月报|自动.{0,4}报告/u' => ['ai.scheduled-report'],
        '/打印|签字/u' => ['print.design-template', 'print.signature-field'],
        '/导入|导出|excel|表格.{0,4}(导|传)/iu' => ['data.import', 'data.export'],
        '/手机/u' => ['message.mobile-form', 'message.mobile-remind'],
        '/外部|客户自己填|不登录|公开|业主|住户|访客/u' => ['form.public-fill', 'tools.survey-to-form'],
        // 狠测 P10：「业主能不能自己扫个码就报修」
        // H3：扫码看详情 / 一物一码 / 打印带码（message.qr-asset、message.qr-field-print），不只扫码填
        '/扫(个|一个|一下)?\s*(码|二维码)|扫一扫|二维码/u' => ['message.qr-fill', 'message.qr-asset', 'message.qr-field-print', 'form.public-fill'],
        // H3：回写原单据（生成规则里的回写）、拍照识别（AI 小工具）
        '/回写|写回|反写|(改|写|同步|带)回(原|来源|上游)/u' => ['form.write-back', 'print.docgen-limits'],
        '/语音(输入|录入|转文字|填)|说话.{0,4}(填|录|转文字)/u' => ['ai.voice-input', 'form.voice-input'],
        '/OCR|ocr|识别(证书|证件|证照|铭牌|身份证|发票|执照|图片|照片|文字)|拍照.{0,6}(识别|自动填|自动录)/u' => ['form.ocr', 'ai.bind-tool', 'ai.tool-templates'],
        '/按(角色|岗位|身份|职位).{0,4}(看|显示|分)|各看各的/u' => ['data.publish-form', 'data.dashboard-scope'],
        '/看板|图表|饼图|柱状|驾驶舱/u' => ['ai.modify-dashboard', 'data.dashboard-scope'],
    ];

    /**
     * 资料库和代码对不上、已经对着代码核实过的条目（product/studio-handoff/C-说人话.md 第 3 节）：
     * 在 AI 工作台里按代码事实整段替换资料库的说法，别让模型同时看到两个入口。资料库本身先不改，
     * 资料库更新后删掉这里对应的条目。每条后面写了代码出处。
     *
     * 只换列出来的字段（summary / steps / nav / alternatives / cannot），其余照资料库。
     */
    public const STUDIO_OVERRIDES = [
        // 第 1、2 条：AI 系统在「CUBE系统设置」里被隐藏，权限只能在「AI 系统设置 → 表单权限」调；发布默认「全员 · 本人数据」
        // overlay/vueweb/src/views/ai-system/components/form-permissions-dialog.vue:26-30、55-58、330；ai-system/index.vue:425-431
        'data.publish-form' => [
            'summary' => 'AI 生成的系统：到「AI 系统设置」，在这套系统的卡片上点「表单权限」，给每张单据设「仅添加数据 / 添加并管理本人数据 / 添加并管理本部门数据 / 添加并管理全部数据」。AI 发布时已默认设成「全员 · 添加并管理本人数据」（每人只看自己录的）。',
            'steps' => [
                '打开「AI 系统设置」，找到这套系统的卡片',
                '要给谁设权限，先在卡片上点「可见成员」把他加进来',
                '点「表单权限」，在左边选中单据',
                '按人设权限类型：门店店长选「添加并管理本部门数据」（门店要先在「组织权限 → 内部组织」建成部门，店员挂在这个部门下），区域经理和老板选「添加并管理全部数据」，店员保持「添加并管理本人数据」',
                '保存',
            ],
            'nav' => [['label' => 'AI 系统设置', 'path' => '/ai-system'], ['label' => '内部组织', 'path' => '/org-permission/internal-org']],
        ],
        // ai-system/index.vue:425-431（卡片上的「可见成员」「表单权限」）
        'data.open-system' => [
            'summary' => 'AI 生成的系统：在「AI 系统设置」的系统卡片上点「可见成员」把员工加进来，再点「表单权限」给每张单据设谁能看哪些数据。',
            'steps' => [
                '打开「AI 系统设置」，找到这套系统的卡片',
                '点「可见成员」，勾选员工，保存',
                '点「表单权限」，给单据设权限类型和成员，保存',
                '让员工刷新页面',
            ],
            'nav' => [['label' => 'AI 系统设置', 'path' => '/ai-system']],
        ],
        // 第 7 条：AI 生成的统计是数据工厂数据流，由对话里的 regenerate_data_flow 加（ModifyOps::ALLOWED）；
        // 「AI 系统设置」卡片上只有 可见成员 / 表单权限 / 打开工作台 / AI问数 / 产品编辑（ai-system/index.vue:425-445），没有统计设置
        'integration.scheduled-jobs' => [
            'alternatives' => [
                '要定时出数（如每月哪个店问题最多），直接在对话里说「按门店统计每月的问题数」，AI 来加统计报表；「AI 系统设置」里没有统计或汇总的设置',
                '到期、定时提醒在「基础设置 → 消息推送设置」里配',
            ],
        ],
        'datafactory.realtime' => [
            'alternatives' => [
                'AI 生成的统计在对话里让 AI 加或改；「AI 系统设置」里没有统计设置',
                '急着看时，在数据工厂列表点「更新数据」手动跑一次',
            ],
        ],
    ];

    /** 给模型的入口说明：AI 生成的系统只有这几个入口，不要说别的路（复测 R3、R4 说错过） */
    public const STUDIO_ENTRANCES = '【AI 生成的系统在哪设】「AI 系统设置」里这套系统的卡片上只有「可见成员」「表单权限」「打开工作台」「AI问数」「产品编辑」：'
        .'谁能看哪些数据在「表单权限」里设；加单据、改填写项、改审批、加统计报表都回工作台用对话改；'
        .'提醒和定时通知在「基础设置 → 消息推送设置」。AI 生成的系统不在「CUBE系统设置」里，不要让用户去那里找，也不要编出「AI 系统设置」里没有的设置（例如按门店汇总）。';

    /** 第 8、9 条：出处已经失效、内容没核实的条目，工作台里不引用 */
    public const UNVERIFIED = [
        'billing.pay-methods',
        'billing.alipay-wechat',
        'market.pay-methods',
        'partner.delegate-data-visibility',
    ];

    /** 资料库里其余条目写的「CUBE系统设置 / 发布表单」是手工系统的入口；AI 生成的系统走这两条路（ai-system/index.vue:425-431、ai.ai-system-manual-edit） */
    private const STUDIO_PERMISSION_STEP = '在「AI 系统设置」的系统卡片上点「表单权限」设置';

    private const STUDIO_STRUCTURE_STEP = 'AI 生成的系统不能手工改结构，回 AI 工作台用对话改';

    /** 资料库没写、对着代码核实过的补充（条目内容不冲突，只是多一句） */
    public const STUDIO_NOTES = [
        // ModifyOps::ALLOWED 的 set_node_fields（editable / readonly / hidden），A 组 2026-12-17 起支持；谁能看哪些单子在「表单权限」（ai-system/index.vue:425-431）
        'form.field-permission' => 'AI 生成的系统同样没有「某一项按人隐藏」的设置。单据要审批时，审批每一步能填、只能看、看不到哪几项，可以直接在对话里跟 AI 说（例如「复查那一步看不到整改费用」），AI 来改；谁能看到哪些单子，到「AI 系统设置」的系统卡片上点「表单权限」设置。',
    ];

    /** @var array<string, array<string, mixed>>|null */
    private static ?array $entries = null;

    private static string $loadedFrom = '';

    /** @return array<string, array<string, mixed>> 全部条目，按 id */
    public static function entries(): array
    {
        $dir = self::dir();

        if (self::$entries !== null && self::$loadedFrom === self::from()) {
            return self::$entries;
        }

        $entries = [];
        $on = self::ext();

        try {
            foreach (glob($dir.'/*.json') ?: [] as $file) {
                $data = json_decode((string) file_get_contents($file), true);
                $module = is_array($data) ? (string) ($data['module'] ?? basename($file, '.json')) : '';

                foreach (is_array($data['entries'] ?? null) ? $data['entries'] : [] as $entry) {
                    if (is_array($entry) && is_string($entry['id'] ?? null)) {
                        $entry['__module'] = $module;
                        $entries[$entry['id']] = $on ? ExtFacts::guide($module, $entry) : $entry;
                    }
                }
            }
        } catch (Throwable $e) {
            Log::warning('ai.platform_facts.load_failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);
        }

        self::$loadedFrom = self::from();

        return self::$entries = $entries;
    }

    /** @return array{modules: int, entries: int} */
    public static function stats(): array
    {
        $entries = self::entries();

        return ['modules' => count(array_unique(array_column($entries, '__module'))), 'entries' => count($entries)];
    }

    /** @return array<string, mixed>|null */
    public static function find(string $id): ?array
    {
        return self::entries()[$id] ?? null;
    }

    /**
     * 工作台里用的那份：按代码核实过的说法覆盖资料库（STUDIO_OVERRIDES），手工系统的入口换成 AI 系统的入口，
     * 出处失效没核实的不给（UNVERIFIED）。
     *
     * @return array<string, mixed>|null
     */
    public static function studio(string $id): ?array
    {
        $entry = self::find($id);

        return $entry === null ? null : self::studioView($entry);
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>|null
     */
    private static function studioView(array $entry): ?array
    {
        $id = (string) ($entry['id'] ?? '');

        if (in_array($id, self::UNVERIFIED, true)) {
            return null;
        }

        if (isset(self::STUDIO_OVERRIDES[$id])) {
            return array_replace($entry, self::STUDIO_OVERRIDES[$id]);
        }

        $manual = static fn (string $t): bool => (bool) preg_match('/CUBE ?系统设置|cube-system|栏目配置/u', $t);

        // 步骤：权限那几步换成「表单权限」，搭建那几步换成「回工作台说」，相邻重复的只留一句
        $steps = [];
        foreach (array_map('strval', (array) ($entry['steps'] ?? [])) as $step) {
            if (preg_match('/发布表单|内部权限/u', $step) === 1) {
                $step = self::STUDIO_PERMISSION_STEP;
            } elseif ($manual($step)) {
                $step = self::STUDIO_STRUCTURE_STEP;
            }
            if (end($steps) !== $step) {
                $steps[] = $step;
            }
        }
        $entry['steps'] = $steps;

        $nav = array_values(array_filter((array) ($entry['nav'] ?? []), static fn ($n): bool => ! (is_array($n) && $manual((string) ($n['label'] ?? '').' '.($n['path'] ?? '')))));
        if (count($nav) !== count((array) ($entry['nav'] ?? [])) && ! in_array('AI 系统设置', array_column($nav, 'label'), true)) {
            $nav[] = ['label' => 'AI 系统设置', 'path' => '/ai-system'];
        }
        $entry['nav'] = $nav;

        $entry['alternatives'] = array_values(array_filter(array_map('strval', (array) ($entry['alternatives'] ?? [])), static fn (string $a): bool => ! $manual($a)));
        $entry['summary'] = preg_replace('/点「发布表单」→「内部权限」/u', '在「AI 系统设置」的系统卡片上点「表单权限」', (string) ($entry['summary'] ?? '')) ?? '';

        return $entry;
    }

    /** @var list<string>|null */
    private static ?array $uiNames = null;

    /**
     * 资料库里出现的界面叫法：菜单名（nav 的 label）和步骤里用「」括起来的按钮、选项名，例如「表单日期提醒」「审批流设置」。
     * 说话层（PlainReply）不改写这些，用户要照着去点。
     *
     * @return list<string>
     */
    public static function uiNames(): array
    {
        if (self::$uiNames !== null && self::$loadedFrom === self::from()) {
            return self::$uiNames;
        }

        $names = [];
        foreach (self::entries() as $entry) {
            foreach ((array) ($entry['nav'] ?? []) as $nav) {
                $label = is_array($nav) ? trim((string) preg_replace('/^打开\s*/u', '', (string) ($nav['label'] ?? ''))) : '';
                if ($label !== '') {
                    $names[$label] = true;
                }
            }
            $text = implode("\n", array_map(static fn ($v): string => is_array($v) ? implode("\n", array_map('strval', array_filter($v, 'is_string'))) : (string) $v, [
                $entry['summary'] ?? '', $entry['steps'] ?? [], $entry['alternatives'] ?? [], $entry['cannot'] ?? [], $entry['can'] ?? [],
            ]));
            if (preg_match_all('/「([^「」\n]{2,16})」/u', $text, $m) > 0) {
                foreach ($m[1] as $name) {
                    $names[trim($name)] = true;
                }
            }
        }

        return self::$uiNames = array_keys($names);
    }

    /** 测试换资料库目录用 */
    public static function flush(): void
    {
        self::$entries = null;
        self::$uiNames = null;
        self::$loadedFrom = '';
    }

    /**
     * 按这句话找最相关的几条（只找企业侧、和搭系统有关的分类）。
     *
     * @param  list<string>  $exclude
     * @return list<array<string, mixed>>
     */
    public static function relevant(string $text, int $limit = 4, array $exclude = []): array
    {
        $text = trim($text);
        if ($text === '' || $limit <= 0) {
            return [];
        }

        $entries = self::entries();
        $scores = [];

        foreach (self::HINTS as $pattern => $ids) {
            if (preg_match($pattern, $text) === 1) {
                foreach ($ids as $rank => $id) {
                    if (isset($entries[$id]) && ! in_array($id, self::UNVERIFIED, true)) {
                        $scores[$id] = ($scores[$id] ?? 0) + 30 - $rank;
                    }
                }
            }
        }

        $plain = self::han($text);
        $grams = self::grams($plain);

        foreach ($entries as $id => $entry) {
            if (($entry['audience'] ?? 'tenant') !== 'tenant' || in_array($entry['__module'], self::OFF_TOPIC_MODULES, true) || in_array($id, self::UNVERIFIED, true)) {
                continue;
            }
            $score = 0.0;

            foreach ((array) ($entry['keywords'] ?? []) as $keyword) {
                $k = self::han((string) $keyword);
                if (mb_strlen($k) >= 2 && str_contains($plain, $k)) {
                    $score += 2 + mb_strlen($k);
                }
            }

            $best = 0.0;
            foreach ([...(array) ($entry['questions'] ?? []), (string) ($entry['title'] ?? '')] as $question) {
                $q = self::grams(self::han((string) $question));
                if ($q !== []) {
                    $best = max($best, count(array_intersect_key($grams, $q)) / sqrt(count($q)));
                }
            }
            $score += $best * 4;

            if ($score >= 8) {
                $scores[$id] = ($scores[$id] ?? 0) + $score;
            }
        }

        foreach ($exclude as $id) {
            unset($scores[$id]);
        }
        arsort($scores);

        return array_values(array_map(static fn (string $id): array => $entries[$id], array_slice(array_keys($scores), 0, $limit)));
    }

    /**
     * 一条压成一段话：「标题」：做得到 / 部分做得到 / 做不到（版本）。摘要。做不到：…。替代办法：…。在哪设：…。
     *
     * @param  array<string, mixed>  $entry
     */
    public static function line(array $entry, bool $studio = true): string
    {
        if ($studio) {
            $entry = self::studioView($entry) ?? $entry;
        }

        $support = match ((string) ($entry['support'] ?? '')) {
            'yes' => '能做',
            'no' => '做不到',
            default => '部分能做',
        };
        $plans = self::plans((array) ($entry['plans'] ?? []));
        $text = '「'.($entry['title'] ?? '').'」'.$support.($plans !== '' ? '（'.$plans.'）' : '').'：'.trim((string) ($entry['summary'] ?? ''));

        $cannot = array_slice(array_filter(array_map('strval', (array) ($entry['cannot'] ?? []))), 0, 2);
        if ($cannot !== []) {
            $text .= ' 限制：'.implode('；', $cannot).'。';
        }
        $alt = array_slice(array_filter(array_map('strval', (array) ($entry['alternatives'] ?? []))), 0, 2);
        if ($alt !== []) {
            $text .= ' 替代办法：'.implode('；', $alt).'。';
        }
        $nav = array_filter(array_map(static fn ($n): string => is_array($n) ? (string) ($n['label'] ?? '') : '', (array) ($entry['nav'] ?? [])));
        if ($nav !== []) {
            $text .= ' 入口：'.implode('、', array_slice($nav, 0, 2)).'。';
        }
        if ($studio && isset(self::STUDIO_NOTES[$entry['id'] ?? ''])) {
            $text .= ' 【AI 工作台补充】'.self::STUDIO_NOTES[$entry['id']];
        }

        return '- '.preg_replace('/[。．]{2,}/u', '。', $text);
    }

    /**
     * 给所有生成阶段的系统提示词（PlatformPrimer::capabilities 里用）：常用的那一小组。
     */
    public static function primer(): string
    {
        $lines = [];
        foreach (self::CORE as $id) {
            $entry = self::find($id);
            if ($entry !== null) {
                $lines[] = self::line($entry);
            }
        }

        if ($lines === []) {
            return '';
        }

        return "【平台能力说明（摘自平台教程资料库，以此为准，不要凭印象）】\n"
            .implode("\n", $lines)."\n"
            .'上面的提醒、通知、谁能看哪些数据、定时统计，都是系统发布后由管理员在平台里配置的，不是单据里的一项：'
            .'不要为了它们去加「是否已提醒」「提醒状态」「数据范围」这类要人手填的项，也不要说已经替用户配好了。'
            ."\n".self::STUDIO_ENTRANCES;
    }

    /**
     * 回答问题、出方案、修改时附上的一段：这句话相关的条目 + 做不到时怎么说。没有相关条目时只给规则。
     */
    public static function block(string $text, int $limit = 4): string
    {
        $lines = array_map(static fn (array $e): string => self::line($e), self::relevant($text, $limit));

        $rules = "【做不到时怎么说】\n"
            ."- 照上面的能力说明回答，说明里写「做不到」的绝不承诺，「部分能做」的要把限制说出来，涉及版本的说清楚哪个版本起能用。\n"
            ."- 分三句：能做到哪一步 → 哪一点做不到 → 平台里能用的替代办法（照「替代办法」「入口」写，告诉他在哪个菜单、怎么点），最后问他这样行不行。\n"
            ."- 平台能做、但这次对话里没法替他改的（例如日期提醒、提交提醒、谁能看哪些数据），直接说「这个要在发布后到某某菜单里设」，并写出入口和几步做法；不要假装已经做了。\n"
            .'- 不要只说「找技术支持」「问管理员」：先把平台里自己能做的办法说出来。';

        if ($lines === []) {
            return $rules;
        }

        return "【和这句话相关的平台能力（摘自平台教程资料库，以此为准）】\n".implode("\n", $lines)."\n\n".$rules;
    }

    /**
     * 「去找技术支持」这类回答后面补上的一段：资料库里有步骤的，直接告诉他在哪、怎么做。找不到就返回 ''。
     */
    public static function howTo(string $text): string
    {
        foreach (self::relevant($text, 3) as $entry) {
            $entry = self::studioView($entry) ?? $entry;
            $note = self::STUDIO_NOTES[$entry['id']] ?? '';
            $steps = array_slice(array_filter(array_map('strval', (array) ($entry['steps'] ?? []))), 0, 5);
            $alt = array_slice(array_filter(array_map('strval', (array) ($entry['alternatives'] ?? []))), 0, 2);

            if ($note === '' && $steps === [] && $alt === []) {
                continue;
            }

            $out = '在平台里可以自己这样做（「'.($entry['title'] ?? '').'」）：';
            if ($note !== '') {
                $out .= $note;
            } elseif ($steps !== []) {
                $out .= implode('；', array_map(static fn (int $i, string $s): string => ($i + 1).'. '.$s, array_keys($steps), $steps)).'。';
            }
            if (($entry['support'] ?? '') !== 'yes' && $alt !== []) {
                $out .= ' 也可以：'.implode('；', $alt).'。';
            }

            return preg_replace('/[。．]{2,}/u', '。', $out) ?? $out;
        }

        return '';
    }

    /** @param list<mixed> $plans */
    private static function plans(array $plans): string
    {
        $order = ['free' => '免费版', 'basic' => '基础版', 'pro' => '专业版', 'flagship' => '高阶版'];
        $have = array_values(array_intersect(array_keys($order), array_map('strval', $plans)));

        if ($have === [] || count($have) === count($order)) {
            return '';
        }

        return $order[$have[0]].'及以上';
    }

    /** 名字和「能不能识别」跟着扩展中心开关走，开关变了要重读 */
    private static function from(): string
    {
        return self::dir().(self::ext() ? '|ext:'.(int) ExtFacts::certsReady().(int) ExtFacts::mobileReady().(int) ExtFacts::chatReady() : '');
    }

    private static function ext(): bool
    {
        try {
            return (bool) config('extensions.enabled', false);
        } catch (Throwable) {
            return false;
        }
    }

    private static function dir(): string
    {
        // 纯单元测试里没有容器（拿不到 config）：退回仓库里的资料库目录
        try {
            $dir = (string) config('guide.kb_path');
        } catch (Throwable) {
            $dir = '';
        }

        return rtrim($dir !== '' ? $dir : dirname(__DIR__, 3).'/resources/guide/kb', '/');
    }

    private static function han(string $text): string
    {
        return (string) preg_replace('/[^\p{Han}a-z0-9]+/iu', '', mb_strtolower($text));
    }

    /** @return array<string, true> 两字一组 */
    private static function grams(string $text): array
    {
        static $stop = ['一个' => 1, '什么' => 1, '怎么' => 1, '能不' => 1, '不能' => 1, '可以' => 1, '是不' => 1, '我们' => 1, '他们' => 1, '这个' => 1, '那个' => 1, '一下' => 1, '就是' => 1, '不是' => 1, '没有' => 1, '自己' => 1, '告诉' => 1];
        $out = [];
        $len = mb_strlen($text);

        for ($i = 0; $i < $len - 1; $i++) {
            $g = mb_substr($text, $i, 2);
            if (! isset($stop[$g])) {
                $out[$g] = true;
            }
        }

        return $out;
    }
}
