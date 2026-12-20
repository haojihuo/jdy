<?php

namespace App\Domain\Generation\Chat;

use App\Billing\GenerationEstimate;
use App\Domain\Expert\FormConcept;
use App\Domain\Expert\OutlinePhase;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Modify\LastChange;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\OutlineService;
use App\Models\AiGenSession;

/**
 * F3（2026-12-18 会话 63）：目录阶段（目录排好、还没生成字段）说「把X加上 / 去掉X / X改名为Y」，
 * 不管一行还是几十行，都只是改目录 —— 不调模型、不设计字段、不配审批步骤、不出修改方案。
 *
 * 之前这类话走对话意图判断 → 判成「整块业务调整」→ 出修改方案（深度思考 + 设计字段 + 审批步骤），
 * 一次 27 行花了 91 点还失败了。这里纯规则：
 *   - 加：先在「第一期没放、可以继续加的内容」（蓝图 later，来自专家包）里找名称、模块、是否带审批；
 *     找不到就按名字挑最接近的分组，是否审批按名字推断；
 *   - 加之前查重：和目录里已有的、同一批里的，名字去掉「单 / 表 / 记录」等尾巴后一样的合并成一张；
 *     只是有点像的照加，在回复里点出来让客户选；
 *   - 加完超出这一档的规模就照实说总数、生成时间和点数，不替他删。
 * 改树走 OutlineService::updateColumns（和手工编辑目录同一条路）。
 */
final class OutlineEdit
{
    public const STATUS = '正在核对目录…';

    public const DONE_HINT = 'outline_edit';

    /** 一行就是一条：「把「X」加上」「加上X」「再加一张X」 */
    private const ADD = [
        '/^(?:请|帮我|麻烦)?(?:再)?(?:把|将)(.+?)(?:也|都)?(?:单独)?(?:加上|加进来|加进去|加到目录里?|加入目录|加入|补上|添上|加回来|加一下)(?:吧|啊|呀|哈)?$/u',
        '/^(?:请|帮我|麻烦)?(?:再|也)?(?:单独)?(?:加上|加一张|加个|增加|新增|添加|补上|补一张|补个)(?:一张)?(.+?)(?:吧|啊|呀|哈)?$/u',
    ];

    private const REMOVE = [
        '/^(?:请|帮我|麻烦)?(?:把|将)(.+?)(?:去掉|删掉|删除|拿掉|移除|去除|不要了|删了|去了)(?:吧|啊|呀|哈)?$/u',
        '/^(?:请|帮我|麻烦)?(?:去掉|删掉|删除|拿掉|移除|不要)(.+?)(?:吧|啊|呀|哈|了)?$/u',
    ];

    private const RENAME = [
        '/^(?:请|帮我|麻烦)?(?:把|将)?(.+?)(?:改名为|改名成|改名叫|重命名为|名字改成|名称改为|名称改成|改叫)(.+?)(?:吧|啊|呀|哈)?$/u',
        // 「改成」也常用来改别的（「改成带审批」），只认两边都带书名号的
        '/^(?:请|帮我|麻烦)?(?:把|将)?「([^「」]+)」(?:改成|换成|改为)「([^「」]+)」(?:吧|啊|呀|哈)?$/u',
    ];

    /** 去掉这些尾巴后一样就是同一张表（「试切与寿命验证」「试切与寿命验证单」） */
    private const TAILS = ['登记表', '记录表', '登记单', '确认单', '申请单', '记录单', '登记', '记录', '单据', '台账', '台帐', '表单', '清单', '单', '表'];

    /** 太常见、不能说明两张表像的两字片段 */
    private const GENERIC = ['记录', '登记', '确认', '结果', '管理', '台账', '明细', '检验', '单据', '报告', '申请', '审批', '信息', '情况', '与复', '与关'];

    /** 不在清单里时，名字长这样的按要审批的单据建 */
    private const FLOW_NAME = '/(?:申请|审批|审核|处置|变更|报废|放行|评审|签批)(?:单|表|记录)?$/u';

    public function __construct(
        private readonly BlueprintRepository $blueprints,
        private readonly OutlineService $outline,
        private readonly SessionService $sessions,
        private readonly GenerationEstimate $estimate,
    ) {}

    /** 目录排好、字段还没生成（「确认目录」这一步） */
    public static function stageFits(AiGenSession $session, Blueprint $blueprint): bool
    {
        return $session->isStudio()
            && $session->stage === Stage::Outline
            && $blueprint->formColumns() !== []
            && $blueprint->forms() === [];
    }

    /**
     * 整句话是不是只在改目录：每一行（或「；」分开的每一段）都得是加 / 去掉 / 改名，有一行不是就返回 null，交给原来的路。
     *
     * F4（HK4 N1）：给了当前目录（$blueprint）时，再认口语变体 ——「X也加上吧」「X不要了 / 不用了 / 删了吧」、
     * 一句话点多个（「去掉A、B、C」「A、B都不要了」）、一行里用逗号连着几件（「X也加上吧，Y不要了」）。
     * 变体只在名字对得上时才算：去掉的得是目录里有的表单 / 分组；加的得是行业清单里的、带书名号的，
     * 或名字一看就是张单子（…单 / 表 / 记录 / 台账…）。对不上就返回 null，交给模型 —— 宁可花点数，不误判。
     *
     * @return list<array{op: string, name: string, to?: string, alone?: bool}>|null
     */
    public static function parse(string $text, ?Blueprint $blueprint = null): ?array
    {
        $parts = preg_split('/[\r\n]+|[；;]/u', $text) ?: [];
        $known = $blueprint !== null ? self::known($blueprint) : null;
        $ops = [];

        foreach ($parts as $part) {
            $line = self::clean($part);

            if ($line === '') {
                continue;
            }

            if ($known !== null) {
                $line = self::foldThese($line);
            }

            $lineOps = self::parseLine($line, $known);

            // 「X也加上吧，Y不要了」：整行认不出，就按逗号 / 句号拆开，每段都得认得出
            if ($lineOps === null && $known !== null && preg_match('/[，,。]/u', $line) === 1) {
                $lineOps = [];
                foreach (preg_split('/[，,。]+/u', $line) ?: [] as $segment) {
                    $segment = self::clean($segment);
                    if ($segment === '') {
                        continue;
                    }
                    $segmentOps = self::parseLine($segment, $known);
                    if ($segmentOps === null) {
                        $lineOps = null;

                        break;
                    }
                    array_push($lineOps, ...$segmentOps);
                }
                $lineOps = $lineOps === [] ? null : $lineOps;
            }

            if ($lineOps === null) {
                return null;
            }

            foreach ($lineOps as $op) {
                $ops[] = $op;
                if ($known !== null) {
                    // 同一句里先加后删、先改名后删：后面的话按改过的目录对名字
                    $target = $op['op'] === 'rename' ? (string) $op['to'] : $op['name'];
                    if ($op['op'] !== 'remove') {
                        $known['names'][FormConcept::fold($target)] = $target;
                        $known['cores'][self::core($target)] ??= $target;
                    }
                }
            }
        }

        return $ops === [] ? null : $ops;
    }

    /** F5（HK5 H6）：「A、B、C，这些先都不要了」里回指前面名单的「，这些 / 这几张 / 以上」 */
    private const THESE = '/[，,]\s*(?:这些|那些|这几(?:张|个|项|样)|那几(?:张|个|项|样)|以上这些|以上的?|上面这些|上面几(?:张|个|项)|上面的|它们)(?:表单?|单据|单子)?\s*(?=(?:也|都|就|先|可以|暂时)*(?:不要了|不用了|不需要了|用不上|用不着|不要|不用|不需要|删了|删掉|删除|去掉|去了|拿掉|移除|砍掉)(?:吧|啊|呀|哈|了)?$)/u';

    /** 「A、B，这些先都不要了」→「A、B先都不要了」：只在后面紧跟删除说法时去掉回指，名字照样要逐个对得上目录 */
    private static function foldThese(string $line): string
    {
        return preg_replace(self::THESE, '', $line) ?? $line;
    }

    /** 口语变体：「X也加上吧」「X也要加上」「X要补上」 */
    private const ADD_LOOSE = '/^(?:那|那就|还有|另外|对了)?(.+?)(?:也|都|还)?(?:要|得|需要)?(?:单独)?(?:加上|加进来|加进去|加到目录里?|加入目录|加入|补上|添上|加回来|加一下)(?:吧|啊|呀|哈|了)?$/u';

    /** 口语变体：「X不要了」「X不用了」「X删了吧」「X可以去掉」「A、B都不要」 */
    private const REMOVE_LOOSE = '/^(?:那|那就|还有|另外|对了)?(.+?)(?:也|都|就|先|可以|暂时)*(?:不要了|不用了|不需要了|用不上|用不着|不要|不用|不需要|删了|删掉|删除|去掉|去了|拿掉|移除|砍掉)(?:吧|啊|呀|哈|了)?$/u';

    /** 名字一看就是张单子 */
    private const FORMISH = '/(?:单|表|记录|台账|台帐|档案|卡|报告|计划|清单|登记|日志|履历|名录|库|册|书|报表)$/u';

    /** 列表里的一项还带着动作词：说明拆错了，整行交给模型 */
    private const VERBISH = '/加上|加进|加入|补上|添上|去掉|删|拿掉|移除|改名|改成|改为|改叫|不要|不用|审批|字段/u';

    /**
     * @param  array{names: array<string, string>, cores: array<string, string>, later: list<array<string, mixed>>}|null  $known
     * @return list<array{op: string, name: string, to?: string, alone?: bool}>|null
     */
    private static function parseLine(string $line, ?array $known = null): ?array
    {
        foreach (self::RENAME as $pattern) {
            if (preg_match($pattern, $line, $m) === 1) {
                $from = self::name($m[1]);
                $to = self::name($m[2]);

                if ($known !== null) {
                    // 有目录时：要改名的得对得上（书名号点名的照旧，对不上回「没找到」）
                    $hit = self::resolve($known, $from);
                    if ($hit === null && ! self::quoted($m[1])) {
                        return null;
                    }
                    $from = $hit ?? $from;
                }

                return self::plausibleName($from) && self::plausibleName($to) && $from !== $to
                    ? [['op' => 'rename', 'name' => $from, 'to' => $to]]
                    : null;
            }
        }

        foreach (self::ADD as $pattern) {
            if (preg_match($pattern, $line, $m) === 1) {
                return self::addOps($m[1], str_contains($line, '单独'), $known, false);
            }
        }

        foreach (self::REMOVE as $pattern) {
            if (preg_match($pattern, $line, $m) === 1) {
                return self::removeOps($m[1], $known, false);
            }
        }

        if ($known === null) {
            return null;
        }

        if (preg_match(self::ADD_LOOSE, $line, $m) === 1) {
            return self::addOps($m[1], str_contains($line, '单独'), $known, true);
        }

        if (preg_match(self::REMOVE_LOOSE, $line, $m) === 1) {
            return self::removeOps($m[1], $known, true);
        }

        return null;
    }

    /** @return list<array{op: string, name: string, alone: bool}>|null */
    private static function addOps(string $raw, bool $alone, ?array $known, bool $loose): ?array
    {
        $items = self::items($raw);
        if ($items === null) {
            return null;
        }
        // 复测 F23（HK23 · G-2）：「把赊销申请单和赊销还款单加上」——两段都像张单子（…单 / 表 / 记录…）才按「和 / 跟 / 及 / 与」拆开加两张，
        // 「取衣与服务评价」这种名字里带「与」的不拆；目录 / 行业清单里本来就有这个整名的也不拆
        $split = [];
        foreach ($items as $item) {
            $sub = preg_split('/(?<=单|表|记录|台账|台帐|档案|报告|清单)(?:和|跟|及|与|以及)/u', $item) ?: [$item];
            $whole = $known !== null && (self::resolve($known, self::name($item)) !== null || self::lookup($known['later'], self::name($item)) !== null);
            if (! $whole && ! self::quoted($item) && count($sub) > 1
                && array_filter($sub, static fn (string $x): bool => mb_strlen(trim($x)) < 3 || preg_match(self::FORMISH, trim($x)) !== 1) === []) {
                array_push($split, ...array_map('trim', $sub));
            } else {
                $split[] = $item;
            }
        }
        $items = $split;

        $ops = [];
        foreach ($items as $item) {
            $name = self::name($item);
            if (! self::plausibleName($name)) {
                return null;
            }
            // 有目录时（线上路径）：加的得像张表单 —— 书名号点名的、行业清单里的、名字带单据尾巴的
            if ($known !== null && ! self::quoted($item) && self::lookup($known['later'], $name) === null
                && preg_match(self::FORMISH, $name) !== 1 && self::resolve($known, $name) === null) {
                return null;
            }
            if ($loose && count($items) === 1 && preg_match(self::VERBISH, $name) === 1) {
                return null;
            }
            $ops[] = ['op' => 'add', 'name' => $name, 'alone' => $alone];
        }

        return $ops;
    }

    /** @return list<array{op: string, name: string}>|null */
    private static function removeOps(string $raw, ?array $known, bool $loose): ?array
    {
        $items = self::items($raw);
        if ($items === null) {
            return null;
        }

        $ops = [];
        foreach ($items as $item) {
            $name = self::name($item);
            if (! self::plausibleName($name)) {
                return null;
            }

            if ($known !== null) {
                $hit = self::resolve($known, $name);
                // F8：「A与B和C与D不要了」：整个对不上时，先按目录里的名字从长到短切（名字里本身带「与 / 和」也不会切错）
                if ($hit === null && ($segments = self::segment($known, $name)) !== null) {
                    foreach ($segments as $h) {
                        $ops[] = ['op' => 'remove', 'name' => $h];
                    }

                    continue;
                }
                // 「A和B不要了」：整个对不上时，按「和 / 及 / 跟」拆开，每个都对得上才算
                if ($hit === null && preg_match('/[和及跟]/u', $name) === 1) {
                    $pieces = preg_split('/和|以及|及|跟/u', $name) ?: [];
                    $hits = array_map(static fn (string $p): ?string => self::resolve($known, self::name($p)), $pieces);
                    if (count($pieces) > 1 && ! in_array(null, $hits, true)) {
                        foreach ($hits as $h) {
                            $ops[] = ['op' => 'remove', 'name' => (string) $h];
                        }

                        continue;
                    }
                }
                // 对不上：口语变体一律交给模型；标准句式点的若是像张单子的名字，照旧回「目录里没找到」，否则也交给模型（「不要审批」不是删表）
                if ($hit === null && ($loose || (! self::quoted($item) && preg_match(self::FORMISH, $name) !== 1))) {
                    return null;
                }
                $name = $hit ?? $name;
            }

            $ops[] = ['op' => 'remove', 'name' => $name];
        }

        return $ops;
    }

    /**
     * 「A、B、C」「A，B」拆成几项；一项都还带着动作词就说明不是单纯的名字列表。
     *
     * @return list<string>|null
     */
    private static function items(string $raw): ?array
    {
        $raw = trim($raw);
        if (preg_match('/^[「『《][^「」『』《》]+[」』》]$/u', $raw) === 1) {
            return [$raw];
        }
        $raw = preg_replace('/(?:这|那)?(?:几|两|三|四|五|六|七|八|九|十)(?:张|个|项|样)(?:表单?|单据)?$/u', '', $raw) ?? $raw;
        $raw = preg_replace('/(?:等等|等)$/u', '', trim($raw)) ?? $raw;
        $parts = preg_split('/[、，,／\/]|以及|还有/u', $raw) ?: [];
        $items = [];

        foreach ($parts as $part) {
            $part = trim(preg_replace('/^(?:和|跟|及|还有|再|也)/u', '', trim($part)) ?? $part);
            $part = trim(preg_replace('/(?:也|都|还)$/u', '', $part) ?? $part);
            if ($part === '') {
                continue;
            }
            if (count($parts) > 1 && preg_match(self::VERBISH, $part) === 1) {
                return null;
            }
            $items[] = $part;
        }

        return $items === [] ? null : $items;
    }

    private static function quoted(string $raw): bool
    {
        return preg_match('/[「『《"“].+[」』》"”]/u', $raw) === 1;
    }

    /**
     * 目录里现有的名字（表单 + 分组），去尾巴后的名字也记下来（「供应商评价」对「供应商评价表」）。
     *
     * @return array{names: array<string, string>, cores: array<string, string>, later: list<array<string, mixed>>}
     */
    private static function known(Blueprint $blueprint): array
    {
        $names = [];
        $cores = [];

        foreach ($blueprint->columns() as $column) {
            $name = (string) ($column['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $names[FormConcept::fold($name)] = $name;
            if (($column['node_type'] ?? '') !== 'group') {
                $cores[self::core($name)] ??= $name;
            }
        }

        return ['names' => $names, 'cores' => $cores, 'later' => self::laterForms($blueprint)];
    }

    /**
     * F8：一串名字按目录里的原名最长匹配切开，名字之间只能隔「和 / 与 / 及 / 以及 / 跟 / 还有」；
     * 切不干净（剩下认不得的字）就 null，交给原来的路。至少切出两张才算。
     *
     * @return list<string>|null
     */
    private static function segment(array $known, string $text): ?array
    {
        $names = array_values(array_unique(array_values($known['names'])));
        usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $out = [];
        $rest = $text;
        while ($rest !== '') {
            $hit = null;
            foreach ($names as $n) {
                if ($n !== '' && str_starts_with($rest, $n)) {
                    $hit = $n;

                    break;
                }
            }
            if ($hit === null) {
                return null;
            }
            $out[] = $hit;
            $rest = substr($rest, strlen($hit));
            $rest = preg_replace('/^(?:以及|还有|和|与|及|跟)/u', '', $rest) ?? $rest;
        }

        return count($out) >= 2 ? array_values(array_unique($out)) : null;
    }

    /** 名字对上目录里的哪一张（返回目录里的原名）；对不上 null */
    private static function resolve(array $known, string $name): ?string
    {
        if ($name === '') {
            return null;
        }

        return $known['names'][FormConcept::fold($name)] ?? $known['cores'][self::core($name)] ?? null;
    }

    /** 表单名：不能太长、不能还带着别的要求（「X加上，要带审批」那种交给原来的路） */
    private static function plausibleName(string $name): bool
    {
        $len = mb_strlen($name);

        return $len >= 2 && $len <= 30
            && preg_match('/[，,。:：？?！!]|字段|审批流|审批步骤|一下|这个|那个|这些|那些|它们?/u', $name) !== 1;
    }

    private static function clean(string $line): string
    {
        $line = trim(preg_replace('/^\s*(?:[-*•·]|\d+[.、)）])\s*/u', '', $line) ?? $line);

        return trim(preg_replace('/[。！!，,\s]+$/u', '', $line) ?? $line);
    }

    private static function name(string $raw): string
    {
        $name = trim($raw);
        $name = preg_replace('/^(?:一张|一个|张|个)/u', '', $name) ?? $name;
        // F8：trim() 的字符表按字节算，「“”‘’」会把以 0x80/0x98/0x99/0x9C/0x9D 结尾的汉字（「规则」的「则」）削掉半个字，改按字符去
        $name = preg_replace('/^[\s"\'“”‘’]+|[\s"\'“”‘’]+$/u', '', $name) ?? $name;

        if (preg_match('/^「(.+)」$/u', $name, $m) === 1 || preg_match('/^『(.+)』$/u', $name, $m) === 1 || preg_match('/^《(.+)》$/u', $name, $m) === 1) {
            $name = $m[1];
        }

        $name = preg_replace('/^(?:表单|单据|表)\s*/u', '', $name) ?? $name;

        return trim(str_replace(['「', '」', '『', '』'], '', $name));
    }

    // ---------- 执行 ----------

    /**
     * @param  list<array{op: string, name: string, to?: string, alone?: bool}>  $ops
     * @param  array<string, mixed>  $selection
     * @return array<string, mixed> ChatService 那一套返回
     */
    public function apply(AiGenSession $session, string $text, array $selection, ?int $userId, array $ops): array
    {
        $this->sessions->recordUserSay($session, $session->stage, $text, $selection);

        $before = $this->blueprints->latest($session);
        $plan = $this->plan($before, $ops);
        $result = ['blueprint_id' => null, 'version' => null];

        if ($plan['changed']) {
            try {
                $record = $this->outline->updateColumns($session, $plan['columns'], null, false, $userId);
                $result = ['blueprint_id' => $record->id, 'version' => $record->version];
            } catch (BlueprintValidationException $e) {
                return $this->reply($session, '目录没改成：'.$e->getMessage().' 您可以换个说法再说一次，或者告诉我哪些要留下。', 'clarify', $result);
            }
        }

        $after = $this->blueprints->latest($session->refresh());

        return $this->reply($session, $this->summary($session, $before, $after, $plan), $plan['changed'] ? 'edit' : 'question', $result, $plan['changed'] ? self::changeLines($plan) : []);
    }

    /**
     * F5（HK5 H7）：规则改目录也和模型改一样，落成一条「改了什么」的消息 —— 说「撤回」/ 点「撤回这次改动」能回到改之前那一版。
     *
     * @return list<string>
     */
    private static function changeLines(array $plan): array
    {
        $lines = [];
        foreach ($plan['added'] as $a) {
            $lines[] = '目录里加了「'.$a['name'].'」';
        }
        foreach ($plan['removed'] as $n) {
            $lines[] = '目录里去掉了「'.$n.'」';
        }
        foreach ($plan['renamed'] as [$from, $to]) {
            $lines[] = '目录里「'.$from.'」改名为「'.$to.'」';
        }

        return $lines;
    }

    /**
     * @param  list<string>  $changes  改了目录时的改动清单（撤回用）
     * @return array<string, mixed>
     */
    private function reply(AiGenSession $session, string $text, string $kind, array $result, array $changes = []): array
    {
        $message = $this->sessions->recordMessage($session, $session->stage, 'system', $text);
        if ($changes !== [] && $result['blueprint_id'] !== null) {
            $message->update([
                'blueprint_id' => $result['blueprint_id'],
                'payload_json' => array_replace(is_array($message->payload_json) ? $message->payload_json : [], [LastChange::PAYLOAD_KEY => $changes]),
            ]);
        }

        return [
            'kind' => $kind,
            'intent' => ['kind' => 'outline_edit', 'confidence' => 1.0, 'reason' => '目录阶段的增删改名', 'source' => 'rules'],
            'reply' => $text,
            'ops' => [],
            'notes' => [],
            'needs_clarification' => $kind === 'clarify',
            'resume_stage' => null,
            'blueprint_id' => $result['blueprint_id'],
            'version' => $result['version'],
            'proposal' => null,
            'action_id' => null,
            'status_hint' => $kind === 'edit' ? self::DONE_HINT : '',
        ];
    }

    /**
     * 纯计算：改完的整棵树 + 回复要用的各种清单。
     *
     * @param  list<array{op: string, name: string, to?: string, alone?: bool}>  $ops
     * @return array{columns: list<array<string, mixed>>, changed: bool, added: list<array{name: string, group: string, flow: bool, listed: bool, new_group: bool}>, merged: list<array{0: string, 1: string}>, existing: list<array{0: string, 1: string}>, similar: list<array{0: string, 1: string}>, removed: list<string>, renamed: list<array{0: string, 1: string}>, missing: list<string>, conflicts: list<string>}
     */
    public function plan(Blueprint $blueprint, array $ops): array
    {
        $columns = array_values(array_map(static fn (array $c): array => $c, $blueprint->columns()));
        $later = self::laterForms($blueprint);
        $out = ['added' => [], 'merged' => [], 'existing' => [], 'similar' => [], 'removed' => [], 'renamed' => [], 'missing' => [], 'conflicts' => []];
        $seq = 0;

        foreach ($ops as $op) {
            $name = $op['name'];

            if ($op['op'] === 'remove') {
                $index = self::find($columns, $name);
                if ($index === null) {
                    $out['missing'][] = $name;

                    continue;
                }
                $columns = self::removeAt($columns, $index);
                $out['removed'][] = $name;

                continue;
            }

            if ($op['op'] === 'rename') {
                $index = self::find($columns, $name);
                $clash = self::find($columns, (string) $op['to']);
                if ($index === null) {
                    $out['missing'][] = $name;
                } elseif ($clash !== null && $clash !== $index) {
                    $out['conflicts'][] = sprintf('目录里已有「%s」，「%s」没改名', $columns[$clash]['name'], $columns[$index]['name']);
                } else {
                    $out['renamed'][] = [(string) $columns[$index]['name'], (string) $op['to']];
                    $columns[$index]['name'] = (string) $op['to'];
                }

                continue;
            }

            // ---- 加 ----
            $spec = self::lookup($later, $name);
            $name = $spec['name'] ?? $name;

            if (($hit = self::find($columns, $name)) !== null) {
                $out['existing'][] = [$name, (string) $columns[$hit]['name']];

                continue;
            }

            if (! ($op['alone'] ?? false) && ($twin = self::twin($columns, $name)) !== null) {
                // 刚在这一批里加的就是「合并」，目录里原来就有的就是「已有」
                $addedNow = in_array($twin, array_column($out['added'], 'name'), true);
                $out[$addedNow ? 'merged' : 'existing'][] = [$name, $twin];

                continue;
            }

            $flow = $spec !== null ? $spec['node_type'] === 'flow_form' : preg_match(self::FLOW_NAME, $name) === 1;
            [$groupKey, $groupName, $module, $newGroup] = self::groupFor($columns, $blueprint, $spec, $name);

            if ($newGroup) {
                $columns[] = ['key' => $groupKey, 'name' => $groupName, 'node_type' => 'group', 'parent_key' => null, 'module' => null];
            }

            $like = self::alike($columns, $name);
            $oldKey = (string) ($spec['key'] ?? '');
            $columns = self::insertAfterGroup($columns, $groupKey, [
                // 复测 F5 · G5：删掉又加回来的用原来的 key（锁、生成规则、看板认的是它）
                'key' => $oldKey !== '' && ! in_array($oldKey, array_column($columns, 'key'), true) ? $oldKey : 'frm_'.($module !== '' ? $module : 'extra').'_add'.(++$seq),
                'name' => $name,
                'node_type' => $flow ? 'flow_form' : 'form',
                'parent_key' => $groupKey,
                'module' => $module !== '' ? $module : null,
                'purpose' => mb_substr((string) ($spec['purpose'] ?? ''), 0, 200),
                'needs_print' => false,
            ]);
            $out['added'][] = ['name' => $name, 'group' => $groupName, 'flow' => $flow, 'listed' => $spec !== null, 'new_group' => $newGroup];

            if ($like !== null) {
                $out['similar'][] = [$name, $like];
            }
        }

        $changed = $out['added'] !== [] || $out['removed'] !== [] || $out['renamed'] !== [];

        return ['columns' => self::dropEmptyGroups($columns), 'changed' => $changed] + $out;
    }

    // ---------- 回复 ----------

    private function summary(AiGenSession $session, Blueprint $before, Blueprint $after, array $plan): string
    {
        $lines = [];

        if ($plan['added'] !== []) {
            $byGroup = [];
            foreach ($plan['added'] as $a) {
                $byGroup[$a['group']][] = '「'.$a['name'].'」'.($a['flow'] ? '（带审批）' : '');
            }
            $lines[] = sprintf('已在目录里加了 %d 张表单：', count($plan['added']));
            foreach ($byGroup as $group => $names) {
                $lines[] = '· '.$group.'：'.implode('、', $names);
            }
            $guessed = array_values(array_filter($plan['added'], static fn (array $a): bool => ! $a['listed']));
            if ($guessed !== []) {
                $lines[] = '其中'.implode('、', array_map(static fn (array $a): string => '「'.$a['name'].'」', $guessed)).'不在行业清单里，按名字放进了上面的分组，要不要审批是按名字判断的，不对可以在目录里改。';
            }
        }

        foreach ($plan['merged'] as [$name, $kept]) {
            $lines[] = sprintf('「%s」和「%s」说的是同一张表，只加了「%s」；确实要分成两张，就说「把「%s」单独加上」。', $name, $kept, $kept, $name);
        }

        foreach ($plan['existing'] as [$name, $has]) {
            $lines[] = $name === $has
                ? sprintf('「%s」目录里已经有了，没有重复加。', $name)
                : sprintf('目录里已有「%s」，和「%s」是同一张，没有重复加；确实要另建一张，就说「把「%s」单独加上」。', $has, $name, $name);
        }

        if ($plan['similar'] !== []) {
            $pairs = array_map(static fn (array $p): string => '「'.$p[0].'」和「'.$p[1].'」', $plan['similar']);
            $lines[] = '这几组名字相近，内容可能有重叠：'.implode('；', $pairs).'。都先加上了，只要其中一张的话告诉我去掉哪张。';
        }

        if ($plan['removed'] !== []) {
            $lines[] = '已从目录里去掉：'.implode('、', array_map(static fn (string $n): string => '「'.$n.'」', $plan['removed'])).'。';
            // F5（HK5 H1）：一个模块的表删光了，模块也跟着取消勾选，照实说
            $dropped = self::droppedModules($before, $after);
            if ($dropped !== []) {
                $lines[] = implode('、', array_map(static fn (string $n): string => '「'.$n.'」', $dropped)).'这块的表单都去掉了，这块业务也一起取消了。';
            }
            // F5（HK5 H7）：删表直接生效，但能撤回（模型改目录也一样）
            $lines[] = '去错了可以说「撤回」，目录会回到刚才的样子。';
        }

        if ($plan['renamed'] !== []) {
            $lines[] = '已改名：'.implode('、', array_map(static fn (array $p): string => '「'.$p[0].'」→「'.$p[1].'」', $plan['renamed'])).'。';
        }

        foreach ($plan['conflicts'] as $c) {
            $lines[] = $c.'。';
        }

        if ($plan['missing'] !== []) {
            $lines[] = '目录里没找到'.implode('、', array_map(static fn (string $n): string => '「'.$n.'」', $plan['missing'])).'，请对照目录里的名字再说一次。';
        }

        if ($plan['changed']) {
            $scale = $this->scaleLine($session, $before, $after);
            if ($scale !== '') {
                $lines[] = $scale;
            }
            $lines[] = '这一步只排目录：字段、审批步骤等您确认目录、开始生成时再按行业资料配。';
        }

        return $lines === [] ? '目录没有变化。' : implode("\n", $lines);
    }

    /** @return list<string> 这次改目录被取消勾选的模块（中文名；没有中文名的不列） */
    private static function droppedModules(Blueprint $before, Blueprint $after): array
    {
        $gone = array_diff($before->selectedModuleKeys(), $after->selectedModuleKeys());
        $names = [];
        foreach ($before->modules() as $module) {
            $name = trim((string) ($module['name'] ?? ''));
            if (in_array($module['key'] ?? null, $gone, true) && $name !== '' && preg_match('/\p{Han}/u', $name) === 1) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** 加完以后的规模：超出这一档就照实说总数和影响，不替他删 */
    private function scaleLine(AiGenSession $session, Blueprint $before, Blueprint $after): string
    {
        $was = count($before->formColumns());
        $now = count($after->formColumns());

        if ($now === $was) {
            return '';
        }

        $size = (string) ($after->get('outline_scale.size') ?? '');
        [$label, $low, $high] = match ($size) {
            'full' => ['完整档', 0, (int) config('ai_generation.outline_phase.max', 80)],
            'standard' => ['标准档', (int) config('ai_generation.outline_phase.standard_min', 40), (int) config('ai_generation.outline_phase.standard_max', 60)],
            'lite' => ['精简档', 0, (int) config('ai_generation.outline_phase.lite', config('ai_generation.outline_phase.single', 15))],
            default => ['', 0, 0],
        };

        $line = sprintf('目录现在共 %d 张表单（原来 %d 张）', $now, $was);

        if ($high > 0 && $now > $high) {
            $line .= sprintf('，超出了%s建议的 %s 张', $label, $low > 0 ? $low.'–'.$high : '不超过 '.$high);
            $line .= sprintf('：生成大约要 %s 分钟（原来约 %s 分钟），预计约 %d 点（原来约 %d 点）',
                self::minutes(GenerationEstimate::minutesFor($now)), self::minutes(GenerationEstimate::minutesFor($was)),
                $this->estimate->pointsFor($now, $session), $this->estimate->pointsFor($was, $session));
            $line .= '。我没有删任何一张；嫌多可以说「去掉X」，或在目录里直接删。';

            return $line;
        }

        return $line.sprintf('，生成预计约 %d 点、%s 分钟。', $this->estimate->pointsFor($now, $session), self::minutes(GenerationEstimate::minutesFor($now)));
    }

    private static function minutes(float $m): string
    {
        return rtrim(rtrim(number_format($m, 1, '.', ''), '0'), '.');
    }

    // ---------- 查找 / 查重 ----------

    /** @return list<array{name: string, node_type: string, purpose: string, needs: array<int, string>, module: string, module_name: string}> */
    private static function laterForms(Blueprint $blueprint): array
    {
        $out = [];

        foreach (OutlinePhase::later($blueprint) as $module) {
            foreach ($module['forms'] as $form) {
                $out[] = [
                    'name' => (string) ($form['name'] ?? ''),
                    'node_type' => (string) ($form['node_type'] ?? 'form'),
                    'purpose' => (string) ($form['purpose'] ?? ''),
                    'needs' => (array) ($form['needs'] ?? []),
                    'module' => (string) ($module['module'] ?? ''),
                    'module_name' => (string) ($module['name'] ?? ''),
                ];
            }
        }

        // 复测 F5 · G5：目录阶段删掉过的表单也算「认得的」：加回来时照原来的模块、分组、key 放回去，
        // 不当成「不在行业清单里」塞进「补充表单」
        foreach ((array) $blueprint->get('outline_removed', []) as $r) {
            if (is_array($r) && trim((string) ($r['name'] ?? '')) !== '') {
                $out[] = [
                    'name' => (string) $r['name'],
                    'node_type' => (string) ($r['node_type'] ?? 'form'),
                    'purpose' => (string) ($r['purpose'] ?? ''),
                    'needs' => [],
                    'module' => (string) ($r['module'] ?? ''),
                    'module_name' => (string) ($r['group_name'] ?? ''),
                    'key' => (string) ($r['key'] ?? ''),
                ];
            }
        }

        return $out;
    }

    /** 在可以继续加的清单里找：同名优先，其次去掉尾巴后一样 */
    private static function lookup(array $later, string $name): ?array
    {
        $fold = FormConcept::fold($name);
        foreach ($later as $form) {
            if (FormConcept::fold($form['name']) === $fold) {
                return $form;
            }
        }
        $core = self::core($name);
        foreach ($later as $form) {
            if (self::core($form['name']) === $core) {
                return $form;
            }
        }

        return null;
    }

    /** 目录里同名的栏目（表单优先，其次分组） */
    private static function find(array $columns, string $name): ?int
    {
        $fold = FormConcept::fold($name);
        $group = null;

        foreach ($columns as $i => $column) {
            if (FormConcept::fold((string) ($column['name'] ?? '')) !== $fold) {
                continue;
            }
            if (($column['node_type'] ?? '') !== 'group') {
                return $i;
            }
            $group ??= $i;
        }

        return $group;
    }

    /** 目录里去掉尾巴后和它一样的表单 */
    private static function twin(array $columns, string $name): ?string
    {
        $core = self::core($name);

        foreach ($columns as $column) {
            if (($column['node_type'] ?? '') !== 'group' && self::core((string) ($column['name'] ?? '')) === $core) {
                return (string) $column['name'];
            }
        }

        return null;
    }

    /** 名字有点像的（至少两个不常见的两字片段重合）：照加，回复里点出来 */
    private static function alike(array $columns, string $name): ?string
    {
        $mine = self::pieces($name);
        $best = null;
        $bestScore = 1;

        foreach ($columns as $column) {
            if (($column['node_type'] ?? '') === 'group') {
                continue;
            }
            $other = (string) ($column['name'] ?? '');
            $score = count(array_intersect($mine, self::pieces($other)));
            if ($score > $bestScore) {
                $best = $other;
                $bestScore = $score;
            }
        }

        return $best;
    }

    /** @return list<string> */
    private static function pieces(string $name): array
    {
        $core = self::core($name);
        $out = [];

        for ($i = 0; $i < mb_strlen($core) - 1; $i++) {
            $piece = mb_substr($core, $i, 2);
            if (preg_match('/^\p{Han}{2}$/u', $piece) === 1 && ! in_array($piece, self::GENERIC, true)) {
                $out[] = $piece;
            }
        }

        return array_values(array_unique($out));
    }

    private static function core(string $name): string
    {
        $core = FormConcept::fold($name);

        do {
            $before = $core;
            foreach (self::TAILS as $tail) {
                if (str_ends_with($core, $tail) && mb_strlen($core) - mb_strlen($tail) >= 2) {
                    $core = mb_substr($core, 0, mb_strlen($core) - mb_strlen($tail));

                    break;
                }
            }
        } while ($core !== $before);

        return $core;
    }

    /**
     * 放进哪个分组：清单里的按模块（grp_模块）；没有那个分组就新建。不在清单里的按名字挑最像的分组。
     *
     * @return array{0: string, 1: string, 2: string, 3: bool}  分组 key、分组名、模块、是不是新建的分组
     */
    private static function groupFor(array $columns, Blueprint $blueprint, ?array $spec, string $name): array
    {
        $groups = array_values(array_filter($columns, static fn (array $c): bool => ($c['node_type'] ?? '') === 'group'));

        if ($spec !== null && $spec['module'] !== '') {
            $module = $spec['module'];
            foreach ($groups as $g) {
                if ($g['key'] === 'grp_'.$module) {
                    return [$g['key'], (string) $g['name'], $module, false];
                }
            }
            // 分组 key 不按 grp_模块 起的：看这个模块的表单挂在哪个分组下
            foreach ($columns as $c) {
                if (($c['node_type'] ?? '') !== 'group' && ($c['module'] ?? '') === $module && ($c['parent_key'] ?? '') !== '') {
                    foreach ($groups as $g) {
                        if ($g['key'] === $c['parent_key']) {
                            return [$g['key'], (string) $g['name'], $module, false];
                        }
                    }
                }
            }
            $groupName = $spec['module_name'] !== '' ? $spec['module_name'] : (string) (collect($blueprint->modules())->firstWhere('key', $module)['name'] ?? $module);

            return ['grp_'.$module, $groupName, $module, true];
        }

        // 不在清单里：名字和哪个分组（连同分组下的表单名）重合的片段最多
        $mine = self::pieces($name);
        $best = null;
        $bestScore = 0;
        foreach ($groups as $g) {
            $text = (string) $g['name'];
            foreach ($columns as $c) {
                if (($c['parent_key'] ?? null) === $g['key']) {
                    $text .= (string) $c['name'];
                }
            }
            $score = count(array_intersect($mine, self::pieces($text)));
            if ($score > $bestScore) {
                $best = $g;
                $bestScore = $score;
            }
        }

        if ($best !== null) {
            $module = '';
            foreach ($columns as $c) {
                if (($c['parent_key'] ?? null) === $best['key'] && is_string($c['module'] ?? null) && $c['module'] !== '') {
                    $module = $c['module'];

                    break;
                }
            }

            return [(string) $best['key'], (string) $best['name'], $module, false];
        }

        foreach ($groups as $g) {
            if ($g['key'] === 'grp_extra') {
                return ['grp_extra', (string) $g['name'], '', false];
            }
        }

        return ['grp_extra', '补充表单', '', true];
    }

    /** 插在这个分组最后一个子栏目后面（新分组放最后） */
    private static function insertAfterGroup(array $columns, string $groupKey, array $column): array
    {
        $at = null;
        foreach ($columns as $i => $c) {
            if (($c['key'] ?? null) === $groupKey || ($c['parent_key'] ?? null) === $groupKey) {
                $at = $i;
            }
        }

        if ($at === null) {
            $columns[] = $column;

            return $columns;
        }

        array_splice($columns, $at + 1, 0, [$column]);

        return $columns;
    }

    /** 去掉一个栏目；是分组就连同下面的表单 */
    private static function removeAt(array $columns, int $index): array
    {
        $key = (string) ($columns[$index]['key'] ?? '');
        $isGroup = ($columns[$index]['node_type'] ?? '') === 'group';

        return array_values(array_filter($columns, static fn (array $c, int $i): bool => $i !== $index
            && ! ($isGroup && ($c['parent_key'] ?? null) === $key), ARRAY_FILTER_USE_BOTH));
    }

    private static function dropEmptyGroups(array $columns): array
    {
        $used = [];
        foreach ($columns as $c) {
            if (($c['parent_key'] ?? null) !== null) {
                $used[$c['parent_key']] = true;
            }
        }

        return array_values(array_filter($columns, static fn (array $c): bool => ($c['node_type'] ?? '') !== 'group' || isset($used[$c['key']])));
    }
}
