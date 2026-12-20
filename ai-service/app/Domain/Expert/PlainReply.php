<?php

namespace App\Domain\Expert;

use App\Models\AiGenMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 说话层兜底（product/41 第 6 节「说话层兜底」）：AI 的话发给用户之前，把技术词换成业务话。
 *
 * 只查词表，不调模型。词表换不了的（字段编码、操作名、英文标识这类）从话里去掉，记一条日志
 * （ai.plain_reply.unmapped），以后据此补词表。
 *
 * 不改写的情况：
 *   - 用户自己在这一轮说了这个词（他说「把状态改成下拉」，AI 回「下拉」才对得上，见第 3.3 节）；
 *   - 管理员、服务商打开了「看技术细节」：接口原话和改写后的都给，前端按开关挑（tech_content）。
 *
 * 另外一件事：回复只叫用户「去找技术支持 / 问管理员」时，按资料库补上平台里自己能做的办法（第 5.4 节）。
 */
final class PlainReply
{
    /**
     * 技术词 → 业务说法。strtr 按最长的先换，所以「表单字段」会先于「表单」「字段」。
     * 换成 '' 的是可以直接去掉、不影响意思的词。
     */
    public const WORDS = [
        // 界面上的按钮、菜单名照原样（用户要照着去点）
        '表单权限' => '表单权限',
        '发布表单' => '发布表单',
        '表单设计' => '表单设计',
        // 单据
        '流程表单' => '要审批的单据',
        '普通表单' => '单据',
        '子表单' => '明细',
        '子表' => '明细',
        '明细表' => '明细',
        '哪个表单' => '哪张单子',
        '哪张表单' => '哪张单子',
        '表单字段' => '填写项',
        '表单' => '单据',
        // 填写项
        '字段权限' => '谁能看到这一项',
        '字段类型' => '填写方式',
        '人员字段' => '选人的一项',
        '成员字段' => '选人的一项',
        '关联字段' => '从别的单据里选的一项',
        '字段' => '填写项',
        '控件类型' => '填写方式',
        '控件属性' => '这一项怎么填',
        '控件' => '填写项',
        '单行文本' => '文字',
        '多行文本' => '多行文字',
        '下拉多选' => '多选',
        // 「下拉选项」整个换，不然「下拉」→「选项」后成了「选项选项」（狠测 P11）
        '下拉选项' => '选项',
        '下拉选择框' => '选项',
        '下拉选择' => '选项',
        '下拉框' => '选项',
        '下拉' => '选项',
        '记录项' => '填写项',
        '流水号' => '自动编号',
        // 审批
        '审批流程' => '审批',
        '审批流' => '审批',
        '审批链' => '审批',
        '审批节点' => '审批步骤',
        '流程节点' => '审批步骤',
        '节点' => '步骤',
        '审批环节' => '审批步骤',
        // 看板、统计
        // F4（HK4 L4）：「驾驶舱」不再换成「经营看板」—— 生成的菜单就叫「经营驾驶舱」、首页叫「X驾驶舱」，
        // 书名号里的页面名又照原样留着，换了反而一张卡里两种叫法。统一用界面上的「驾驶舱」
        '数据驾驶舱' => '驾驶舱',
        '仪表盘' => '看板',
        '聚合页' => '汇总表',
        '数据流' => '统计',
        // 目录、结构
        '栏目树' => '菜单目录',
        '栏目' => '菜单',
        '版式' => '样式',
        '行业蓝本' => '行业常见做法',
        '蓝本' => '行业常见做法',
        // 权限
        '数据隔离' => '按人分开看数据',
        '数据可见范围' => '谁能看哪些数据',
        '可见范围' => '谁能看哪些数据',
    ];

    /**
     * 界面上真实存在的功能、菜单、按钮名：照原样，不改写（用户要照着去找、去点）。
     * 复测 R2：「表单日期提醒」被换成了界面上没有的「单据日期提醒」。
     * 这里列的是前端（overlay/vueweb）里写死的叫法；资料库里的菜单名和「」里的按钮名由 PlatformFacts::uiNames() 自动补上。
     */
    public const UI_NAMES = [
        '表单日期提醒', '表单权限', '发布表单', '表单设计', '表单设计器', '表单编辑', '新建表单', '新建流程表单', '复制表单',
        '审批流设置', '流程设计', '消息推送设置', 'AI 系统设置', 'CUBE系统设置', '数据工厂设置', '字段唯一', '字段属性',
        '审核节点', '栏目配置', '新建仪表盘', '仪表盘编辑', '仪表盘展示', '聚合页编辑', '聚合页展示', '新建聚合页', '新建数据流',
    ];

    /** @var array<string, string>|null 不改写的界面名 → 原样 */
    private static ?array $keep = null;

    /** @return array<string, string> */
    private static function keep(): array
    {
        if (self::$keep !== null) {
            return self::$keep;
        }

        $names = self::UI_NAMES;
        try {
            $names = [...$names, ...PlatformFacts::uiNames()];
        } catch (Throwable) {
            // 资料库读不到时只用写死的那些
        }

        $words = array_keys(array_filter(self::WORDS, static fn (string $to, string $from): bool => $to !== $from, ARRAY_FILTER_USE_BOTH));
        $keep = [];
        foreach ($names as $name) {
            if (isset(self::WORDS[$name])) {
                continue;
            }
            foreach ($words as $word) {
                if (str_contains($name, $word)) {
                    $keep[$name] = $name;
                    break;
                }
            }
        }

        return self::$keep = $keep;
    }

    /** 换不了、只能去掉的：英文标识、操作名、JSON 之类 */
    private const UNMAPPED = '/[（(]\s*(?:[a-z][a-z0-9]*_[a-z0-9_]+|[a-z]+[0-9]+)\s*[）)]|(?<![a-z0-9_])(?:[a-z][a-z0-9]*_[a-z0-9_]+|json|schema|key|ops?|id)(?![a-z0-9_])/iu';

    /** 回复里只叫人去找别人 */
    private const PASS_THE_BUCK = '/技术支持|找(?:平台的?)?(?:管理员|客服)|问(?:一下)?(?:平台的?)?管理员|帮不上忙|不敢乱指路/u';

    /**
     * @param  string  $userText  这一轮用户自己说的话：他说过的技术词不换
     * @return array{text: string, changed: bool, replaced: list<string>, unmapped: list<string>}
     */
    public static function rewrite(string $text, string $userText = ''): array
    {
        if (trim($text) === '') {
            return ['text' => $text, 'changed' => false, 'replaced' => [], 'unmapped' => []];
        }

        // 界面名放进同一张表、换成它自己：strtr 先匹配最长的，界面名就整个保住了
        $map = self::keep() + self::WORDS;
        // 用户说过的技术词不换；他提到界面名（「表单权限」）不算说了技术词
        $used = array_filter(array_keys($map), static fn (string $w): bool => $userText !== '' && $map[$w] !== $w && str_contains($userText, $w));

        foreach (array_keys($map) as $word) {
            foreach ($used as $u) {
                if (str_contains($word, $u) || str_contains($u, $word)) {
                    unset($map[$word]);
                    break;
                }
            }
        }

        $replaced = array_values(array_filter(array_keys($map), static fn (string $w): bool => $map[$w] !== $w && str_contains($text, $w)));
        $out = self::translate($text, $map);

        $unmapped = [];
        if (preg_match_all(self::UNMAPPED, $out, $m) > 0) {
            foreach ($m[0] as $hit) {
                // 用户自己说的英文（「把 CRM 加上」）不动
                if ($userText === '' || ! str_contains(mb_strtolower($userText), mb_strtolower(\App\Support\Text::trim($hit, '（）() ')))) {
                    $unmapped[] = trim($hit);
                }
            }
            $unmapped = array_values(array_unique($unmapped));
            foreach ($unmapped as $hit) {
                $out = str_replace($hit, '', $out);
            }
        }

        // 换完去掉多出来的空格、重复的字
        $out = (string) preg_replace(['/[ \t]{2,}/u', '/(?<=\p{Han}) (?=[\p{Han}，。、：；！？])|(?<=[，。、：；！？]) (?=\p{Han})/u', '/「」|『』|“”/u'], [' ', '', ''], $out);
        $out = (string) preg_replace(['/(填写项|单据|审批|步骤|明细|选项)\1/u', '/单单据/u'], ['$1', '单'], $out);

        return ['text' => $out, 'changed' => $out !== $text, 'replaced' => $replaced, 'unmapped' => $unmapped];
    }

    /**
     * 「没做到 / 报错」这类句子里的「栏目」多半指的是一张单据（「栏目 frm_x 不存在」「父栏目不存在」），
     * 照常换成「菜单」会让人以为是建菜单失败（会话 120：用户看到「菜单不存在」，后面的问答顺着说「去管理菜单里自己建栏目」）。
     * 这些句子里改用不会误导的说法；其余句子照常。
     */
    public const FAILURE_WORDS = [
        '栏目树' => '目录',
        '父栏目' => '上级分组',
        '栏目' => '单据',
    ];

    /** 一行话是不是在说「没做到 / 出错」 */
    private const FAILURE_LINE = '/没做成|没做到|没有改动|没改动|没有改|没改成|没能|没落下|没写对|没加上|没有加|卡在|卡住|不存在|找不到|没找到|建不出|做不了|失败|出错|报错|驳回|没成功/u';

    /** 按行换词：说「没做到 / 出错」的行用 FAILURE_WORDS 盖掉「栏目」的常规换法，其余行照常 */
    private static function translate(string $text, array $map): string
    {
        if (preg_match(self::FAILURE_LINE, $text) !== 1) {
            return strtr($text, $map);
        }

        $failMap = $map;
        foreach (self::FAILURE_WORDS as $from => $to) {
            // 用户这一轮自己说了「栏目」（已从 $map 去掉）就照他的说法，不换
            if (isset($map['栏目']) || ! str_contains($from, '栏目')) {
                $failMap[$from] = $to;
            }
        }
        foreach (array_keys(self::keep()) as $ui) {
            $failMap[$ui] = $ui;
        }

        $lines = preg_split('/(\R)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];

        foreach ($lines as $i => $line) {
            if ($line === "\n" || $line === "\r\n" || $line === "\r") {
                continue;
            }
            $lines[$i] = strtr($line, preg_match(self::FAILURE_LINE, $line) === 1 ? $failMap : $map);
        }

        return implode('', $lines);
    }

    /**
     * 回复只叫人去找技术支持时，按资料库补上自己能做的办法。资料库里没有对得上的就原样返回。
     */
    public static function withHowTo(string $text, string $userText): string
    {
        if (preg_match(self::PASS_THE_BUCK, $text) !== 1 || str_contains($text, '在平台里可以自己这样做')) {
            return $text;
        }

        $how = PlatformFacts::howTo(trim($userText."\n".$text));

        return $how === '' ? $text : rtrim($text)."\n\n".$how;
    }

    /**
     * 一条消息给前端时的两种说法：content 给普通用户（改写后），tech_content 是原话（只在不一样时给）。
     *
     * @return array{content: string, tech_content?: string}
     */
    public static function present(AiGenMessage $message, string $content): array
    {
        if ($message->role !== 'system' || ! in_array($message->kind ?: 'say', ['say'], true) || trim($content) === '') {
            return ['content' => $content];
        }

        try {
            $userText = self::userTextOf($message);
            $plain = self::withHowTo($content, $userText);
            $result = self::rewrite($plain, $userText);

            if ($result['unmapped'] !== [] && Cache::add('ai:plain-reply:logged:'.$message->id, 1, now()->addDays(7))) {
                Log::info('ai.plain_reply.unmapped', [
                    'session_id' => $message->session_id,
                    'message_id' => $message->id,
                    'words' => array_slice($result['unmapped'], 0, 20),
                ]);
            }

            return $result['text'] === $content
                ? ['content' => $content]
                : ['content' => $result['text'], 'tech_content' => $content];
        } catch (Throwable $e) {
            Log::warning('ai.plain_reply.failed', ['message_id' => $message->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return ['content' => $content];
        }
    }

    /**
     * 给方案卡用：分析、假设、方案条目、问题都换成业务话；原样的放在 tech 里给「看技术细节」。
     *
     * @param  array<string, mixed>  $card  GenerationPresenter::proposal 的结果
     * @return array<string, mixed>
     */
    public static function proposal(array $card): array
    {
        try {
            $user = (string) ($card['instruction'] ?? '');
            $say = static fn (mixed $v): mixed => is_string($v) ? self::rewrite($v, $user)['text'] : $v;
            $tech = ['analysis' => $card['analysis'] ?? '', 'assumptions' => $card['assumptions'] ?? [], 'plan' => $card['plan'] ?? []];

            $card['analysis'] = $say($card['analysis'] ?? '');
            $card['assumptions'] = array_map($say, is_array($card['assumptions'] ?? null) ? $card['assumptions'] : []);

            if (is_array($card['plan'] ?? null)) {
                $card['plan']['summary'] = $say($card['plan']['summary'] ?? '');
                $card['plan']['items'] = array_map(static function ($item) use ($say) {
                    if (is_array($item)) {
                        foreach (['title', 'detail'] as $k) {
                            if (isset($item[$k])) {
                                $item[$k] = $say($item[$k]);
                            }
                        }
                    }

                    return $item;
                }, is_array($card['plan']['items'] ?? null) ? $card['plan']['items'] : []);
            }

            foreach (['questions', 'open_questions'] as $key) {
                if (is_array($card[$key] ?? null)) {
                    $card[$key] = array_map(static function ($q) use ($say) {
                        if (is_array($q) && isset($q['text'])) {
                            $q['text'] = $say($q['text']);
                        }

                        return $q;
                    }, $card[$key]);
                }
            }

            if ($card['analysis'] !== $tech['analysis'] || $card['assumptions'] !== $tech['assumptions'] || $card['plan'] !== $tech['plan']) {
                $card['tech'] = $tech;
            }

            return $card;
        } catch (Throwable $e) {
            Log::warning('ai.plain_reply.proposal_failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return $card;
        }
    }

    /** 这一轮用户说的话（同一回合里 role=user 的那条）。一次请求里同一回合只查一次 */
    private static function userTextOf(AiGenMessage $message): string
    {
        static $memo = [];

        $turn = (string) ($message->turn_id ?? '');
        if ($turn === '') {
            return '';
        }

        if (! array_key_exists($turn, $memo)) {
            if (count($memo) > 500) {
                $memo = [];
            }
            $memo[$turn] = (string) AiGenMessage::query()
                ->where('session_id', $message->session_id)
                ->where('turn_id', $turn)
                ->where('role', 'user')
                // 复测 N9：同一回合里还记着发给模型的提示词（role=user、is_conversation=0，满篇「表单」「栏目」），
                // 不能当成客户说过的话，不然回复里的技术词一个都不换
                ->where('is_conversation', true)
                ->orderBy('id')
                ->value('content');
        }

        return $memo[$turn];
    }
}
