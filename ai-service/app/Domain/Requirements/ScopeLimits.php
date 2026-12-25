<?php

namespace App\Domain\Requirements;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\LastChange;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;

/**
 * 建系统阶段客户亲口划的范围：不要哪些、别单开哪些、就要哪几个、就要几个。
 *
 * 和需求锁（Modify/RequirementLocks）一个思路：是客户自己定下来的，后面谁都不能悄悄推翻。
 * 需求锁管「改」，这里管「建」—— 追问卡勾模块、规划目录时照着它裁，超出的不建，并告诉客户裁了什么。
 *
 * 狠测 P5：「楼栋那些不用弄」「返修就在原来那张单上记 别另开」「就要报货 下单 验收扣钱 月底对账这几个，
 * 什么库存批次质量的都不要」，结果还是建出了「返修登记」「组织与工厂」。
 *
 * 纯规则、不调模型；只认客户自己说的话（intent_text 和他在对话框里发的），不认模型写的模块说明。
 */
final class ScopeLimits
{
    /** 太泛的名字，单拿出来不算点名（「审批不要了」不是不要哪张表） */
    private const STOP = ['这个', '那个', '这些', '那些', '这块', '那块', '它', '他们', '我们', '审批', '流程', '字段', '表', '单', '表单', '单据', '东西', '功能', '太多', '那么多', '其他', '别的', '其余', '剩下', '模块', '系统', '这样', '那样', '这么', '什么'];

    /** 去掉这些尾巴后再比：「付款登记」→「付款」 */
    private const TAILS = '/(档案|管理|登记|记录|台账|清单|信息|资料|策略|明细|单据|单|表)$/u';

    /** 2 字以内的泛词，拆块比对时不算 */
    private const GENERIC_CHUNKS = ['档案', '管理', '登记', '记录', '台账', '清单', '信息', '资料', '单据', '表单', '明细', '情况', '统计', '报表', '月底', '每月', '每天'];

    /** 小白的叫法 → 系统里常见的叫法 */
    private const SYNONYMS = [
        '下单' => ['订单', '采购单', '采购订'],
        '进货' => ['采购', '进货'],
        '验收' => ['收货', '到货', '入库', '验收'],
        '对账' => ['对账', '结算', '账单'],
        '报货' => ['要货', '报货', '请购', '需求单', '申购'],
        '菜品' => ['物料', '食材', '商品', '原料', '菜品'],
        '扣钱' => ['扣款', '扣罚', '扣钱'],
        '扣款' => ['扣款', '扣罚', '扣钱'],
        '报修' => ['报修', '工单', '维修单', '维修申请'],
        '派单' => ['派单', '派工', '分派'],
        '回访' => ['回访', '满意度', '评价'],
    ];

    /**
     * @param  list<array{term: string, said: string}>  $excluded  不要的
     * @param  list<array{term: string, into: string, said: string}>  $merged  别单开的（并到 into 里，into 可为空）
     * @param  list<string>  $only  就要这几个（空 = 没限定）
     * @param  int|null  $count  就要几个
     * @param  list<array{name: string, said: string}>  $removed  在对话里已经从目录去掉的那几张：只认名字，不拿来裁别的表
     */
    public function __construct(
        public readonly array $excluded = [],
        public readonly array $merged = [],
        public readonly array $only = [],
        public readonly ?int $count = null,
        public readonly string $onlySaid = '',
        private readonly string $heard = '',
        public readonly array $removed = [],
    ) {}

    public static function of(AiGenSession $session): self
    {
        $said = AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where('role', 'user')
            ->where('is_conversation', true)
            ->whereIn('stage', [Stage::Intent->value, Stage::Clarify->value, Stage::Outline->value])
            ->orderBy('id')
            ->limit(40)
            ->get(['id', 'stage', 'content']);
        $edits = self::outlineEdits($session, $said->filter(static fn (AiGenMessage $m): bool => $m->stage === Stage::Outline)->all());
        $handled = [];
        foreach ($said->values() as $i => $message) {
            isset($edits[$message->id]) && $handled[$i + 1] = $edits[$message->id];
        }

        if (array_filter(array_column($handled, 'removed')) !== []) {
            // 去掉以后又在目录页上手工加回来的，也算加回来了
            $now = AiGenBlueprint::query()->where('session_id', $session->id)->where('version', '>', 0)->orderByDesc('version')->first();
            $names = $now === null ? [] : array_map(self::fold(...), array_map('strval', array_column(Blueprint::fromArray($now->blueprint_json)->formColumns(), 'name')));
            foreach ($handled as $i => $edit) {
                $handled[$i]['removed'] = array_values(array_filter($edit['removed'], static fn (string $n): bool => ! in_array(self::fold($n), $names, true)));
            }
        }

        return self::fromSayings([(string) $session->intent_text, ...array_map('strval', $said->pluck('content')->all())], $handled);
    }

    /**
     * 目录排好以后说的「X不要了」，当场就改了目录，去掉的是哪几张是定了的。重新规划时不能再按词去套
     * （说的是「安全操作规程」，却把名字里带「安全」的都裁掉），只认当时真去掉的那几张。
     *
     * 哪句话改了哪一版，看改动那条回复上记的版本；那一版和上一版一比就知道去掉、加上了哪几张。
     * 后来又撤回了的，当没说过。
     *
     * @param  array<int, AiGenMessage>  $said  目录这一步里客户说的话
     * @return array<int, array{terms: list<string>, removed: list<string>, added: list<string>}> 按消息 id
     */
    private static function outlineEdits(AiGenSession $session, array $said): array
    {
        if ($said === []) {
            return [];
        }

        $replies = AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where('role', 'system')
            ->where('id', '>', min(array_map(static fn (AiGenMessage $m): int => (int) $m->id, $said)))
            ->whereNotNull('payload_json')
            ->orderBy('id')
            ->get(['id', 'stage', 'blueprint_id', 'payload_json']);
        $reverted = $replies->map(static fn (AiGenMessage $m): mixed => $m->payload_json['requirements_reverted'] ?? null)
            ->filter(static fn (mixed $r): bool => is_array($r) && ! ($r['restored'] ?? false));
        $out = [];
        $since = 0;

        foreach ($replies as $reply) {
            if ($reply->stage !== Stage::Outline || $reply->blueprint_id === null || ! is_array($reply->payload_json[LastChange::PAYLOAD_KEY] ?? null)) {
                continue;
            }

            $before = array_filter($said, static fn (AiGenMessage $m): bool => $m->id > $since && $m->id < $reply->id);
            $since = (int) $reply->id;
            $change = $before === [] ? null : self::formsChanged($session, (int) $reply->blueprint_id);

            if ($change === null) {
                continue;
            }

            foreach ($before as $message) {
                $undone = ($reply->payload_json['undone'] ?? false)
                    || $reverted->contains(static fn (array $r): bool => $message->id > (int) ($r['after'] ?? 0) && $message->id < (int) ($r['until'] ?? 0));
                $meant = self::meant((string) $message->content, $change, $undone);
                $out[$message->id] = ['terms' => $meant['terms'], 'removed' => $undone ? [] : $meant['removed'], 'added' => $undone ? [] : $change['added']];
            }
        }

        return $out;
    }

    /** @return array{removed: list<string>, added: list<string>, left: list<string>}|null 这一版比上一版少了、多了哪几张表单（改名的不算） */
    private static function formsChanged(AiGenSession $session, int $blueprintId): ?array
    {
        $after = AiGenBlueprint::query()->where('session_id', $session->id)->find($blueprintId);
        $before = $after === null ? null : AiGenBlueprint::query()->where('session_id', $session->id)
            ->where('version', '<', $after->version)->where('version', '>', 0)->orderByDesc('version')->first();

        if ($after === null || $before === null) {
            return null;
        }

        $forms = static fn (AiGenBlueprint $b): array => array_map('strval', array_column(Blueprint::fromArray($b->blueprint_json)->formColumns(), 'name', 'key'));
        [$old, $new] = [$forms($before), $forms($after)];

        // 按名字比；编号没变、名字换成了一个新的，那是改名，两边都不算
        $gone = static fn (array $from, array $to): array => array_values(array_unique(array_filter(
            array_diff($from, $to),
            static fn (string $key): bool => ! isset($to[$key]) || in_array($to[$key], $from, true),
            ARRAY_FILTER_USE_KEY,
        )));

        return ['removed' => $gone($old, $new), 'added' => $gone($new, $old), 'left' => array_values($new)];
    }

    /**
     * 这句话说的是去掉的哪几张、里面哪几个「不要」已经落实了。
     * 「合同台账不要了，库存那些也不用弄」：前半句落实了，后半句目录里没有、没动到谁，照旧当成不要的一类。
     * 「合同那些都不要了」一下去掉好几张、目录里也没剩的，说的就是这一类，也照旧。
     * 没点名就少掉的（两张合成一张）不算客户说的不要。撤回了的，碰到过这几张的说法都不再算数。
     *
     * @param  array{removed: list<string>, added: list<string>, left: list<string>}  $change
     * @return array{terms: list<string>, removed: list<string>}
     */
    private static function meant(string $saying, array $change, bool $undone): array
    {
        $terms = [];
        $removed = [];

        foreach (preg_split('/[\r\n，,。；;！!？?]+/u', self::withoutNotes($saying)) ?: [] as $clause) {
            $refused = self::refusedIn($clause);

            foreach ($refused as $term) {
                $exact = array_filter($change['removed'], static fn (string $n): bool => self::fold($n) === self::fold($term));
                $hit = $exact !== [] ? $exact : array_filter($change['removed'], static fn (string $n): bool => self::hits(self::fold($n), $term));
                $removed = [...$removed, ...$hit];

                if ($hit !== [] && ($undone || count($hit) === 1 || array_filter($change['left'], static fn (string $n): bool => self::hits(self::fold($n), $term)) !== [])) {
                    $terms[] = $term;
                }
            }

            // 「去掉X」「删掉X」：不要在前、名字在后
            if ($refused === [] && preg_match('/(?:去掉|去除|删掉|删除|删了|砍掉|移除|不要|不用|不需要)(?<rest>.+)$/u', $clause, $m) === 1 && preg_match('/合并|并到|并进|并入|合成/u', $clause) !== 1) {
                $rest = self::fold((string) $m['rest']);
                $removed = [...$removed, ...array_filter($change['removed'], static fn (string $n): bool => str_contains($rest, self::fold($n))
                    || self::core($rest) === self::core(self::fold($n)))];
            }
        }

        return ['terms' => $terms, 'removed' => array_values(array_unique($removed))];
    }

    /**
     * @param  list<string>  $sayings  按说话先后
     * @param  array<int, array{terms: list<string>, removed: list<string>, added: list<string>}>  $handled  第几句话已经当场改过目录了：落实了哪几个「不要」，去掉、加上了哪几张
     */
    public static function fromSayings(array $sayings, array $handled = []): self
    {
        $removed = [];
        $excluded = [];
        $merged = [];
        $only = [];
        $onlySaid = '';
        $count = null;

        foreach ($sayings as $at => $saying) {
            foreach ($handled[$at]['added'] ?? [] as $name) {
                unset($removed[self::fold($name)]);
            }
            foreach ($handled[$at]['removed'] ?? [] as $name) {
                $removed[self::fold($name)] = ['name' => $name, 'said' => mb_substr(trim($saying), 0, 40)];
            }
            // intent_text 里攒着「补充说明：…」，按段拆开，后说的覆盖先说的「就要这几个」
            foreach (preg_split('/\n+|补充说明[:：]/u', $saying) ?: [] as $sentence) {
                $sentence = trim($sentence);

                if ($sentence === '') {
                    continue;
                }

                // 括号里是这张表要记的字段（「门店档案（门店名称、店长、地址）」），不是点名的表，先拿掉（试用 B1）
                $plain = self::withoutNotes($sentence);
                $clauses = array_values(array_filter(array_map('trim', preg_split('/[，,。；;！!？?]+/u', $plain) ?: []), static fn (string $c): bool => $c !== ''));
                $sentenceOnly = [];
                $additions = [];

                // 「就三张表：门店档案；巡检单：督导填…；整改单」：冒号后按「；」「、」分的是表名，表名后面的冒号是字段说明
                foreach (preg_split('/[，,。！!？?]+/u', $plain) ?: [] as $chunk) {
                    $sentenceOnly = [...$sentenceOnly, ...self::namedIn(trim($chunk))];
                }
                // 这句已经按冒号认出了点名的表：同一句不再按「就…」拆（会把冒号后的字段说明也当成名字）
                $named = $sentenceOnly !== [];

                foreach ($clauses as $i => $clause) {
                    foreach (array_diff(self::refusedIn($clause), $handled[$at]['terms'] ?? []) as $term) {
                        $excluded[$term] = ['term' => $term, 'said' => $clause];
                    }

                    foreach (self::mergedIn($clause, $clauses[$i - 1] ?? '') as $m) {
                        $merged[$m['term']] = $m + ['said' => $clause];
                    }

                    $list = $named ? [] : self::onlyIn($clause);
                    if ($list !== []) {
                        $sentenceOnly = [...$sentenceOnly, ...$list];
                    }

                    $additions = [...$additions, ...self::addedIn($clause)];

                    $n = self::countIn($clause);
                    if ($n !== null) {
                        $count = $n;
                    }
                }

                if ($sentenceOnly !== []) {
                    $only = $sentenceOnly;
                    $onlySaid = $sentence;
                }

                if ($additions !== [] && $only !== []) {
                    $only = [...$only, ...$additions];
                }
            }
        }

        // 后来又点名要的，不再算不要
        foreach ($only as $want) {
            unset($excluded[$want]);
        }

        return new self(array_values($excluded), array_values($merged), array_values(array_unique($only)), $count, $onlySaid, self::fold(implode("\n", $sayings)), array_values($removed));
    }

    public function isEmpty(): bool
    {
        return $this->excluded === [] && $this->merged === [] && $this->only === [] && $this->count === null && $this->removed === [];
    }

    /** 客户说过不要 / 别单开它：返回他那句原话，没说过返回 null */
    public function refuses(string $name): ?string
    {
        $folded = self::fold($name);

        if ($folded === '') {
            return null;
        }

        foreach ($this->excluded as $item) {
            if (self::hits($folded, $item['term'])) {
                return $item['said'];
            }
        }

        foreach ($this->merged as $item) {
            $term = self::fold($item['term']);
            // 「返修登记」是单开的返修；「派单与完工」里本来就并着完工，不算
            if ($term !== '' && str_starts_with($folded, $term) && ($item['into'] === '' || ! str_contains($folded, self::fold($item['into'])))) {
                return $item['said'];
            }
        }

        return null;
    }

    /** 在「就要这几个」里：名字、拆开的词、常见叫法对上一个就算 */
    public function wanted(string $name): bool
    {
        $folded = self::fold($name);

        foreach ($this->only as $want) {
            foreach (self::variants($want) as $v) {
                if ($v !== '' && str_contains($folded, $v)) {
                    return true;
                }
            }

            $core = self::core($folded);
            if (mb_strlen($core) >= 2 && str_contains(self::fold($want), $core)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 客户话里提到过它（「跟供应商下单」之于「供应商档案」）：被点名的那几样要用到的基础资料，不算超范围。
     * 「组织与工厂」「价格与折扣策略」他一个字没提过。
     */
    public function heard(string $name): bool
    {
        $core = self::core(self::fold($name));

        return mb_strlen($core) >= 2 && $this->heard !== '' && str_contains($this->heard, $core);
    }

    /**
     * 追问卡上的模块：客户说不要的、别单开的、不在「就要这几个」里的，取消勾选、不再标推荐。
     * 模块照样列着，客户想要可以自己勾回来；只是默认不建。
     *
     * @param  array<int, array<string, mixed>>  $modules
     * @return array<int, array<string, mixed>>
     */
    public function applyToModules(array $modules): array
    {
        if ($this->isEmpty() || $modules === []) {
            return $modules;
        }

        $anyWanted = $this->only !== [] && array_filter($modules, fn (array $m): bool => $this->wanted((string) ($m['name'] ?? ''))) !== [];

        foreach ($modules as $i => $module) {
            $name = (string) ($module['name'] ?? '');
            $why = $this->refuses($name);
            $off = $why !== null || ($anyWanted && ! $this->wanted($name) && ! $this->heard($name));

            if ($off) {
                $modules[$i]['selected'] = false;
                $modules[$i]['recommended'] = false;
                $modules[$i]['scope_note'] = $why !== null ? '您说过「'.$why.'」' : '不在您说的「'.mb_substr($this->onlySaid, 0, 40).'」里';
            } elseif ($anyWanted && $this->wanted($name)) {
                // 客户点名要的默认勾上：模型没推荐也一样，否则点「按推荐」就少了他点的表（计划模式复测 N7）
                $modules[$i]['selected'] = true;
                $modules[$i]['recommended'] = true;
            }
        }

        if ($this->count !== null) {
            $on = [];
            foreach ($modules as $i => $module) {
                if ($module['selected'] ?? $module['recommended'] ?? true) {
                    $on[$i] = (string) ($module['name'] ?? '');
                }
            }

            foreach ($this->overCount($on) as $i => $why) {
                $modules[$i]['selected'] = false;
                $modules[$i]['recommended'] = false;
                $modules[$i]['scope_note'] = $why;
            }
        }

        return $modules;
    }

    /**
     * 目录：硬裁。客户说不要的、别单开的、和他点的那几样都不沾边的表单不建；说了个数就只留这么多。
     * 一张都不剩时不裁「不沾边」那一条（多半是叫法差太远），只裁明说不要的。
     *
     * @param  array<int, array<string, mixed>>  $columns
     * @return array{columns: array<int, array<string, mixed>>, dropped: list<array{name: string, why: string}>}
     */
    public function trimColumns(array $columns): array
    {
        if ($this->isEmpty()) {
            return ['columns' => $columns, 'dropped' => []];
        }

        $isForm = static fn (array $c): bool => in_array((string) ($c['node_type'] ?? ''), ['form', 'flow_form'], true);
        $refused = $this->removedIn($columns, $isForm);
        $unwanted = [];

        foreach ($columns as $i => $column) {
            if (! $isForm($column) || isset($refused[$i])) {
                continue;
            }

            $name = (string) ($column['name'] ?? '');
            $why = $this->refuses($name);

            if ($why !== null) {
                $refused[$i] = '您说过「'.$why.'」';
            } elseif ($this->only !== [] && ! $this->wanted($name) && ! $this->heard($name)) {
                $unwanted[$i] = '不在您说的「'.mb_substr($this->onlySaid, 0, 40).'」里';
            }
        }

        $forms = array_keys(array_filter($columns, $isForm));
        $drop = $refused;

        if (count(array_diff($forms, array_keys($refused), array_keys($unwanted))) > 0) {
            $drop += $unwanted;
        }

        // 一张都不剩就不裁了：宁可多一张，也不能交一个空目录
        if (array_diff($forms, array_keys($drop)) === []) {
            return ['columns' => $columns, 'dropped' => []];
        }

        if ($this->count !== null) {
            $kept = [];
            foreach (array_diff($forms, array_keys($drop)) as $i) {
                $kept[$i] = (string) ($columns[$i]['name'] ?? '');
            }

            $drop += $this->overCount($kept);
        }

        if ($drop === []) {
            return ['columns' => $columns, 'dropped' => []];
        }

        $dropped = [];
        foreach ($drop as $i => $why) {
            $dropped[] = ['name' => (string) ($columns[$i]['name'] ?? ''), 'why' => $why];
        }

        $left = array_values(array_diff_key($columns, $drop));
        // 裁空了的分组一起去掉（留一个空的「基础资料」分组也是狠测里挨骂的）
        $parents = [];
        foreach ($left as $column) {
            $parents[(string) ($column['parent_key'] ?? '')] = true;
        }
        $hadChildren = [];
        foreach ($columns as $column) {
            $hadChildren[(string) ($column['parent_key'] ?? '')] = true;
        }
        $left = array_values(array_filter($left, static function (array $c) use ($parents, $hadChildren, $isForm): bool {
            $key = (string) ($c['key'] ?? '');

            return $isForm($c) || ($c['node_type'] ?? '') !== 'group' || ! isset($hadChildren[$key]) || isset($parents[$key]);
        }));

        return ['columns' => $left, 'dropped' => $dropped];
    }

    /**
     * 对话里已经去掉过的那几张，新目录里是哪几个：先认名字一样的；没有一样的，再认只差「单 / 表 / 记录」这类尾巴、
     * 而且只有一张的。对上好几张的不裁 —— 宁可多一张让客户再删，不能替他多删。
     *
     * @param  array<int, array<string, mixed>>  $columns
     * @return array<int, string>  下标 => 原因
     */
    private function removedIn(array $columns, \Closure $isForm): array
    {
        $out = [];
        $names = $this->removed === [] ? [] : array_map(static fn (array $c): string => self::fold((string) ($c['name'] ?? '')), array_filter($columns, $isForm));

        foreach ($this->removed as $item) {
            $name = self::fold($item['name']);
            $hit = array_keys($names, $name, true);

            if ($hit === []) {
                $like = array_keys(array_map(static fn (string $n): string => self::core($n), $names), self::core($name), true);
                $hit = count($like) === 1 ? $like : [];
            }

            foreach ($hit as $i) {
                $out[$i] = '您说过「'.$item['said'].'」';
            }
        }

        return $out;
    }

    /**
     * 「就要 N 个」超出的那些：返回 [下标 => 原因]。
     *
     * 复测 D4 · N1：「就要 4 个：动火作业、受限空间作业、设备点检、隐患排查」——N 说的是 N 样业务，不是 N 张表。
     * 以前按表数截前 4 张，「隐患排查」一个词对上了 3 张表，把「受限空间」「设备点检」挤掉了。
     * 现在：点了名的每一样，对得上的表都留着（一样业务可以有几张表），点名的永远不裁；
     * 没点名的表按目录顺序占剩下的名额（N 减去点名的样数），超出的才裁，并照实说它不属于哪几样。
     * 没点名、只说了个数（「就要 4 个」）时，仍按表数截。
     *
     * @param  array<int, string>  $names  下标 => 名字，按目录顺序
     * @return array<int, string>
     */
    private function overCount(array $names): array
    {
        if ($this->count === null) {
            return [];
        }

        $drop = [];

        if ($this->only === []) {
            foreach (array_slice(array_keys($names), $this->count) as $i) {
                $drop[$i] = '您说了就要 '.$this->count.' 个';
            }

            return $drop;
        }

        // 每张表归到哪一样：先认对得紧的（名字整个对上 / 拆开的词都对上）；
        // 再认名字里含这一样的业务词的（产品定 2026-12-17：点了「隐患排查」，「隐患登记台账」也算在里面，不裁）；
        // 某一样一张都没对紧时，只沾一个词的也算
        $owner = [];
        $strongItems = [];
        foreach ($names as $i => $name) {
            foreach ($this->only as $want) {
                if (self::strongly($name, $want)) {
                    $owner[$i] = $want;
                    $strongItems[$want] = true;

                    break;
                }
            }
        }
        foreach ($names as $i => $name) {
            if (isset($owner[$i])) {
                continue;
            }
            foreach ($this->only as $want) {
                if ((! isset($strongItems[$want]) && self::loosely($name, $want)) || self::sharesBusinessWord($name, $want)) {
                    $owner[$i] = $want;

                    break;
                }
            }
        }

        $slots = max(0, $this->count - count($this->only));
        $list = implode('、', $this->only);

        foreach ($names as $i => $name) {
            if (isset($owner[$i])) {
                continue;
            }
            if ($slots > 0) {
                $slots--;

                continue;
            }

            $drop[$i] = '您说了就要 '.$this->count.' 个（'.$list.'），它不属于这几样';
        }

        return $drop;
    }

    /** 名字和点的那一样对得紧：整个对上、去掉尾巴对上、拆开的词（或常见叫法）全都对上 */
    private static function strongly(string $name, string $want): bool
    {
        $folded = self::fold($name);
        $w = self::fold($want);

        if ($folded === '' || $w === '') {
            return false;
        }

        if (str_contains($folded, $w) || (mb_strlen(self::core($w)) >= 2 && str_contains($folded, self::core($w)))) {
            return true;
        }

        $core = self::core($folded);
        if (mb_strlen($core) >= 2 && str_contains($w, $core)) {
            return true;
        }

        foreach (self::SYNONYMS[$w] ?? [] as $syn) {
            if (str_contains($folded, $syn)) {
                return true;
            }
        }

        if (mb_strlen($w) < 4 || mb_strlen($w) % 2 !== 0) {
            return false;
        }

        $chunks = array_values(array_filter(mb_str_split($w, 2), static fn (string $c): bool => ! in_array($c, self::GENERIC_CHUNKS, true)));
        if (count($chunks) < 2) {
            return false;
        }

        foreach ($chunks as $chunk) {
            $hit = str_contains($folded, $chunk);
            foreach (self::SYNONYMS[$chunk] ?? [] as $syn) {
                $hit = $hit || str_contains($folded, $syn);
            }
            if (! $hit) {
                return false;
            }
        }

        return true;
    }

    /**
     * 名字里含点名那一样的业务词：业务词取点名的头两个字（「隐患排查」的「隐患」、「设备点检」的「设备」），
     * 泛词（台账、记录……）不算；「动火作业」的「作业」不是头两个字，「检维修作业单」不因此算进来。
     */
    private static function sharesBusinessWord(string $name, string $want): bool
    {
        $w = self::fold($want);
        if (mb_strlen($w) < 4) {
            return false;
        }

        $word = mb_substr($w, 0, 2);
        if (in_array($word, self::GENERIC_CHUNKS, true)) {
            return false;
        }

        $folded = self::fold($name);
        foreach ([$word, ...(self::SYNONYMS[$word] ?? [])] as $v) {
            if (mb_strlen($v) >= 2 && str_contains($folded, $v)) {
                return true;
            }
        }

        return false;
    }

    /** 只沾一个词（「设备设施台账」之于「设备点检」） */
    private static function loosely(string $name, string $want): bool
    {
        $folded = self::fold($name);

        foreach (self::variants($want) as $v) {
            if ($v !== '' && str_contains($folded, $v)) {
                return true;
            }
        }

        return false;
    }

    /** 告诉客户裁了什么 */
    public static function droppedText(array $dropped): string
    {
        if ($dropped === []) {
            return '';
        }

        $lines = array_map(static fn (array $d): string => '「'.$d['name'].'」（'.$d['why'].'）', $dropped);

        return '按您定的范围，这些没有建：'.implode('、', $lines).'。要加回来直接说一声。';
    }

    /** 写进追问、规划目录提示词的那一段 */
    public function promptText(): string
    {
        if ($this->isEmpty()) {
            return '';
        }

        $lines = ['## 客户亲口划定的范围（硬约束，超出的会被程序裁掉）'];

        if ($this->only !== []) {
            $lines[] = '- 只要这几样：'.implode('、', $this->only).'（客户原话：「'.mb_substr($this->onlySaid, 0, 60).'」）';
        }
        if ($this->excluded !== []) {
            $lines[] = '- 明确不要：'.implode('、', array_column($this->excluded, 'term'));
        }
        if ($this->removed !== []) {
            $lines[] = '- 客户已经从目录里去掉的表（只是这几张，别的表照常）：'.implode('、', array_column($this->removed, 'name'));
        }
        foreach ($this->merged as $m) {
            $lines[] = '- 「'.$m['term'].'」不单独成表'.($m['into'] !== '' ? '，并在「'.$m['into'].'」里' : '，记在原来那张单上');
        }
        if ($this->count !== null) {
            $lines[] = '- 一共只要 '.$this->count.' 个';
        }

        return implode("\n", $lines);
    }

    // ---------- 读原话 ----------

    /** @return list<string> 「楼栋那些不用弄」「客户档案 价格折扣…这些我都没说要」「什么库存批次质量的都不要」 */
    private static function refusedIn(string $clause): array
    {
        $re = '/^\s*(?:什么|像|还有|另外|把|那|再)?(?<obj>.{2,30}?)(?:那些|这些|那块|这块|那个|这个|这两个|这几个|这俩|之类的?|什么的|的)*(?:我|我们)?(?:都|也|就|先|暂时|全|根本)*'
            .'(?:不用弄|不用建|不用做|不用搞|不用管|不用(?!填|写|选|拍|审|批|太|再|漏|忘|改|动|担心)|不要了?(?!填|写|选|拍|审|批|太|再|漏|忘|改|动|超)|不需要|用不着|没说要|别建|别做|别弄|别搞|不做|去掉|删掉|删了|砍掉)/u';
        $out = [];

        // 一句里说了好几处：「楼栋那些不用弄 业主档案也先不要」
        for ($guard = 0; $guard < 6 && preg_match($re, $clause, $m) === 1; $guard++) {
            $obj = (string) $m['obj'];
            $clause = (string) substr($clause, strlen($m[0]));

            // 「手机号不用填」这类说的是填写项，不是范围
            if (preg_match('/[填写拍]|选择|手动|改成/u', $obj) === 1) {
                continue;
            }

            // 「我也不需要…」「他们都不要」：前面只有人称和语气词，没说不要哪样东西
            if (preg_match('/^(?:我们?|咱们?|你们?|您|他们?|她们?|大家|自己|也|都|就|还|又|其实|反正|现在|目前|暂时|可能|好像|应该|真的|确实|觉得|说|是|那|这|的|[\s、])+$/u', $obj) === 1) {
                continue;
            }

            $out = [...$out, ...self::items($obj, 2, 10)];
        }

        return array_values(array_unique($out));
    }

    /** 去掉括号里的说明（中英文括号，含嵌套） */
    private static function withoutNotes(string $text): string
    {
        for ($guard = 0; $guard < 4; $guard++) {
            $next = (string) preg_replace('/（[^（）]*）|\([^()]*\)/u', '', $text);
            if ($next === $text) {
                break;
            }
            $text = $next;
        }

        return $text;
    }

    /**
     * 「就三张表：门店档案；巡检单；整改单」「只要这几个：报修单、派单、回访」→ 点名的表。
     * 冒号后按「；」分段；一段里表名后面再跟冒号的，冒号后是这张表的字段说明（「巡检单：督导填、巡检日期」只算巡检单）；
     * 没有说明的段按「、」拆。
     *
     * @return list<string>
     */
    private static function namedIn(string $chunk): array
    {
        if (preg_match('/^(?:那|我|我们|反正|其实)*(?:就要|只要|就留|只留|就做|只做|就建|只建|只需要?|就|只)\s*(?:[\d一二两三四五六七八九十]{1,3}\s*(?:个|张|份|块|样)|这几个|这几张|这些)?\s*(?:表单|单据|张表|表|单|模块|块)?\s*[：:](?<list>.+)$/u', $chunk, $m) !== 1) {
            return [];
        }

        $out = [];
        foreach (preg_split('/[；;]+/u', (string) $m['list']) ?: [] as $segment) {
            $segment = trim($segment);
            $names = preg_match('/^(?<name>[^：:、]+?)\s*[：:]/u', $segment, $n) === 1
                ? [(string) $n['name']]
                : (preg_split('/[、\/]+|以及|和|与|及/u', $segment) ?: []);

            foreach ($names as $name) {
                $name = self::clean((string) $name);
                if (mb_strlen($name) < 2 || mb_strlen($name) > 12 || ! self::usable($name)
                    || preg_match('/^[\d一二两三四五六七八九十几]+\s*(个|张|份|块|样|项)/u', $name) === 1) {
                    continue;
                }
                $out[] = $name;
            }
        }

        return array_values(array_unique($out));
    }

    /** @return list<array{term: string, into: string}> 「完工那个跟派单放一起」「返修就在原来那张单上记 别另开」 */
    private static function mergedIn(string $clause, string $previous): array
    {
        $out = [];

        if (preg_match('/(?<a>[^\s，。；]{2,6}?)(?:那个|这个|那块)?(?:跟|和|与|并到|合到|放到|放进)(?<b>[^\s，。；]{2,6}?)(?:那张|那个|的)?(?:放一起|放在一起|合在一起|合一起|合并|一起|一张|里面?)/u', $clause, $m) === 1) {
            $a = self::clean((string) $m['a']);
            if (self::usable($a)) {
                $out[] = ['term' => $a, 'into' => self::clean((string) $m['b'])];
            }
        }

        if (preg_match('/(?:别|不要|不用|无需|不必)(?:再)?(?:另开|单开|单独(?:开|建|做|弄|一张)?|另建|另外(?:建|开)|新开)/u', $clause) === 1) {
            foreach ([$clause, $previous] as $where) {
                if (preg_match('/^(?<a>[^\s，。；]{2,6}?)(?:的话)?(?:就|也|都|直接)?(?:在|记在|放在|写在|记到|放到|是有的|有的)/u', $where, $m) === 1) {
                    $a = self::clean((string) $m['a']);
                    if (self::usable($a)) {
                        $out[] = ['term' => $a, 'into' => ''];

                        break;
                    }
                }
            }
        }

        return $out;
    }

    /** @return list<string> 「就要报货 下单 验收扣钱 月底对账这几个」「就报修、派单、回访」「就留…」 */
    private static function onlyIn(string $clause): array
    {
        if (preg_match('/^(?:那|我|我们|反正|其实)*(?<lead>就要|只要|就留|只留|就做|只做|只需要?|只|就)(?<list>.{2,40}?)(?<tail>这几个|这几样|这几张|这几块|这些|几个|就行了?|就够了?|就好)?$/u', $clause, $m) !== 1) {
            return [];
        }

        $items = self::items((string) $m['list'], 2, 8, true);
        $sure = ($m['tail'] ?? '') !== '' || in_array($m['lead'], ['就要', '只要', '就留', '只留', '就做', '只做'], true);

        return count($items) >= 2 || ($sure && count($items) === 1 && preg_match('/[\s、]/u', (string) $m['list']) !== 1 && ($m['tail'] ?? '') !== '') ? $items : [];
    }

    /** @return list<string> 「再加个供应商和菜品的档案」→ 供应商档案、菜品档案 */
    private static function addedIn(string $clause): array
    {
        if (preg_match('/(?:再加个?|再加上|还要加个?|另外加个?|加个|再要个?|再来个?)(?<list>.{2,30})$/u', $clause, $m) !== 1) {
            return [];
        }

        $items = self::items((string) $m['list'], 2, 10);

        if (count($items) > 1 && preg_match('/(档案|表|单|登记|台账|记录|资料)$/u', (string) end($items), $tail) === 1) {
            foreach ($items as $i => $item) {
                if (preg_match('/(档案|表|单|登记|台账|记录|资料)$/u', $item) !== 1) {
                    $items[$i] = $item.$tail[1];
                }
            }
        }

        return $items;
    }

    /**
     * 「就要 / 一共 / 最多 N 个」才算个数，而且数的得是表：数字后面跟「张 / 份 / 块」，或「个」后面紧跟
     * 表、单、台账、模块、功能、东西、冒号，或「个」就在句末（「就要 4 个」）。
     * 「我们就一个工厂」「一共 3 个厂区」「就 3 个分公司要用」说的是企业情况，不是表数（product/45 S4）。
     */
    private static function countIn(string $clause): ?int
    {
        if (preg_match('/(?:就要|只要|就做|只做|就建|只建|一共|总共|最多|就)\s*(?<n>\d{1,2}|[一二两三四五六七八九十]{1,3})\s*(?:[张份块](?!人|店|小区|师傅|门店|员工|部门|月|天|小时|钟|字|项|点|步|级)|个(?=\s*(?:表|单|台账|模块|功能|东西|[:：]|$)))/u', trim($clause), $m) !== 1) {
            return null;
        }

        $n = self::number((string) $m['n']);

        return $n > 0 ? $n : null;
    }

    /** @return list<string> */
    private static function items(string $raw, int $min, int $max, bool $strict = false): array
    {
        $out = [];

        foreach (preg_split('/[\s、,，和与及\/：:]+|以及/u', $raw) ?: [] as $part) {
            $part = self::clean($part);

            if (mb_strlen($part) < $min || mb_strlen($part) > $max || ! self::usable($part)) {
                continue;
            }

            // 「只要两张表：设备台账和维修记录」里的「两张表」是个数，不是名字
            if (preg_match('/^[\d一二两三四五六七八九十几]+\s*(个|张|份|块|样|项)/u', $part) === 1) {
                continue;
            }

            // 「在原来那张单上记」「别另开」不是名字
            if ($strict && preg_match('/[在把被给让跟说是有了吗呢记开放弄个人]/u', $part) === 1) {
                continue;
            }

            $out[] = $part;
        }

        return array_values(array_unique($out));
    }

    private static function clean(string $part): string
    {
        $part = trim((string) preg_replace('/^(?:那就|就|什么|像|那些|这些|那个|这个|还有|把|再|个)+|(?:那些|这些|那个|这个|这两个|这几个|这俩|啥的|什么的|之类的?|的|吧|了|呀|啊)+$/u', '', trim($part)));

        return str_replace('的', '', $part);
    }

    private static function usable(string $term): bool
    {
        return mb_strlen($term) >= 2 && ! in_array($term, self::STOP, true);
    }

    // ---------- 比名字 ----------

    private static function fold(string $s): string
    {
        return (string) preg_replace('/[\s与和及的、\/（）()·\-]+/u', '', $s);
    }

    private static function core(string $folded): string
    {
        return (string) preg_replace(self::TAILS, '', $folded);
    }

    /** 表单 / 模块名字（已折叠）碰没碰到这个「不要」的词 */
    private static function hits(string $folded, string $term): bool
    {
        $t = self::fold($term);

        if ($t === '') {
            return false;
        }

        if (str_contains($folded, $t)) {
            return true;
        }

        $core = self::core($folded);
        if (mb_strlen($core) >= 2 && str_contains($t, $core)) {
            return true;
        }

        // 「库存批次质量」没断开：按两个字一块拆
        if (mb_strlen($t) >= 6 && mb_strlen($t) % 2 === 0) {
            foreach (mb_str_split($t, 2) as $chunk) {
                if (! in_array($chunk, self::GENERIC_CHUNKS, true) && str_contains($folded, $chunk)) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function variants(string $want): array
    {
        $w = self::fold($want);
        $out = [$w, self::core($w)];

        $chunks = mb_strlen($w) >= 4 && mb_strlen($w) % 2 === 0 ? mb_str_split($w, 2) : [$w];

        foreach ($chunks as $chunk) {
            if (! in_array($chunk, self::GENERIC_CHUNKS, true)) {
                $out[] = $chunk;
            }
        }

        foreach ([$w, ...$chunks] as $piece) {
            foreach (self::SYNONYMS[$piece] ?? [] as $syn) {
                $out[] = $syn;
            }
        }

        return array_values(array_unique(array_filter($out, static fn (string $v): bool => mb_strlen($v) >= 2)));
    }

    private static function number(string $raw): int
    {
        if (ctype_digit($raw)) {
            return (int) $raw;
        }

        $digits = ['一' => 1, '二' => 2, '两' => 2, '三' => 3, '四' => 4, '五' => 5, '六' => 6, '七' => 7, '八' => 8, '九' => 9];

        if (! str_contains($raw, '十')) {
            return max(array_map(static fn (string $c): int => $digits[$c] ?? 0, mb_str_split($raw)));
        }

        [$tens, $ones] = explode('十', $raw, 2);

        return ($tens === '' ? 1 : $digits[$tens] ?? 1) * 10 + ($ones === '' ? 0 : $digits[$ones] ?? 0);
    }
}
