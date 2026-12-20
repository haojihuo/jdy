<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Models\AiGenSession;

/**
 * 目录分期：第一期只放核心表单，其余记成「可以继续加的内容」（蓝图的 later）。
 *
 * 几份行业蓝本加起来上百张表，一次全搭出来，客户看不过来，生成也又慢又贵。
 * 放哪些由规则定：客户点名的一定在，再按蓝本的核心程度和客户提到的往下排；
 * 选中一张表单就把它要关联的基础资料一起带上，关联不会指向没建的表。
 *
 * 只影响新规划的目录。已经出好的目录、老向导不经过这里；客户手工改目录也不裁。
 */
final class OutlinePhase
{
    private const PRIORITY = ['core' => 30, 'recommended' => 15, 'optional' => 10];

    /** 话里带这些字才把「可以继续加的内容」给模型看，改个字段名用不着 */
    private const ADDING = '/加|补|增|新建|还要|还需|还差|继续|剩下|其余|其他|第二期|下一期|二期|也要|也做|做上|搭上/u';

    /** @var array<int, array{name: string, module: string, expert: int, form: array<string, mixed>, score: int, named: bool, excluded: bool}> */
    private array $forms = [];

    /** @var array<int, array<int, int>> 表单下标 => 它要关联的表单下标 */
    private array $needs = [];

    /** @var array<int, true> 选进第一期的表单下标 */
    private array $picked = [];

    /** @var array<string, int> 蓝本里没有的模块 => 留几张 */
    private array $custom = [];

    /** @var array<int, int> 专家 => 已经选了几张 */
    private array $used = [];

    /** @var array<int, array<string, mixed>> */
    private array $modules;

    public readonly int $limit;

    private function __construct(
        private readonly KnowledgePack $pack,
        private readonly UserWish $wish,
        array $modules,
        private readonly int $leadId,
        private readonly int $members,
    ) {
        $this->modules = $modules;
        $this->limit = self::limitFor($wish, $members > 0);
    }

    public static function plan(AiGenSession $session, Blueprint $blueprint, KnowledgePack $pack, ?UserWish $wish = null): self
    {
        $roster = ExpertTeam::roster($session);
        $lead = ExpertTeam::lead($session)['expert_id'] ?? 0;
        $plan = new self($pack, $wish ?? UserWish::of($session, $blueprint), $blueprint->modules(), (int) $lead, count($roster) > 1 ? count(ExpertTeam::members($session)) : 0);
        $plan->collect();
        $plan->link();
        $plan->pick();

        return $plan;
    }

    /** 第一期总共放几张 */
    public static function limitFor(UserWish $wish, bool $team): int
    {
        $max = self::setting('max', 80);

        if ($wish->count !== null) {
            return min($wish->count, $max);
        }

        return $wish->full ? $max : min($team ? self::setting('team', 40) : self::setting('single', 15), $max);
    }

    /** 这个模块第一期建几张；0 = 整个模块留到以后 */
    public function quota(string $moduleKey): int
    {
        $count = $this->custom[$moduleKey] ?? 0;

        foreach ($this->picked as $i => $_) {
            $count += $this->forms[$i]['module'] === $moduleKey ? 1 : 0;
        }

        return $count;
    }

    /** @return array<int, array<string, mixed>> 第一期里这个模块的蓝本表单，按蓝本顺序 */
    public function forms(string $moduleKey): array
    {
        return array_values(array_map(
            static fn (array $f): array => $f['form'],
            array_filter($this->forms, fn (array $f, int $i): bool => isset($this->picked[$i]) && $f['module'] === $moduleKey, ARRAY_FILTER_USE_BOTH),
        ));
    }

    /** 模块清单。客户点名的表单、被关联的基础资料在没勾上的模块里时，那个模块会补勾上 */
    public function modules(): array
    {
        return $this->modules;
    }

    /** 客户自己说了张数：清单只是参考，以他的原话为准 */
    public function counted(): bool
    {
        return $this->wish->count !== null;
    }

    /**
     * 模型多给了就收回到限额以内：点名的、计划里的留下，多出来的记进以后再加。
     *
     * @param  array<int, array<string, mixed>>  $columns  规整过的目录
     * @return array{columns: array<int, array<string, mixed>>, later: array<int, array<string, mixed>>}
     */
    public function settle(array $columns, array $suggested = []): array
    {
        $ranked = [];
        $seen = [];

        foreach ($columns as $i => $column) {
            if (! self::isForm($column)) {
                continue;
            }

            $module = (string) ($column['module'] ?? '');
            $planned = array_filter($this->forms($module), static fn (array $f): bool => FormConcept::same($f, $column)) !== [];
            $ranked[$i] = [$this->wish->names((string) $column['name']) ? 0 : ($planned ? 1 : 3), $seen[$module] = ($seen[$module] ?? 0) + 1, $i];
        }

        // 模型换了个叫法的也算计划里的：每个模块按应有的张数往回补认
        foreach (array_keys($seen) as $module) {
            $left = $this->quota((string) $module) - count(array_filter(
                array_keys($ranked),
                static fn (int $i): bool => $ranked[$i][0] < 3 && (string) ($columns[$i]['module'] ?? '') === (string) $module,
            ));

            foreach ($ranked as $i => $rank) {
                if ($left > 0 && $rank[0] === 3 && (string) ($columns[$i]['module'] ?? '') === (string) $module) {
                    $ranked[$i][0] = 2;
                    $left--;
                }
            }
        }

        asort($ranked);
        $named = count(array_filter($ranked, static fn (array $r): bool => $r[0] === 0));
        $due = $this->counted() ? $named : count(array_filter($ranked, static fn (array $r): bool => $r[0] < 3));
        $keep = min(max($this->limit, $due), self::setting('max', 80));
        $cut = array_slice(array_keys($ranked), $keep);
        $dropped = array_map(static fn (int $i): array => $columns[$i], $cut);
        $columns = array_values(array_diff_key($columns, array_flip($cut)));
        $parents = array_flip(array_filter(array_map(static fn (array $c): string => (string) ($c['parent_key'] ?? ''), $columns)));
        $columns = array_values(array_filter($columns, static fn (array $c): bool => self::isForm($c) || isset($parents[(string) ($c['key'] ?? '')])));

        return ['columns' => $columns, 'later' => $this->leftover($columns, [...$dropped, ...$suggested])];
    }

    // ---------- 以后再加的内容 ----------

    /**
     * 还没加的内容，按模块。已经加进目录的自动消失，不用谁去维护这份清单。
     *
     * @return array<int, array{module: string, name: string, expert_id: int|null, forms: array<int, array{name: string, node_type: string, purpose: string, needs: array<int, string>}>}>
     */
    public static function later(Blueprint $blueprint): array
    {
        $later = [];

        foreach ((array) ($blueprint->get('later') ?? []) as $module) {
            $forms = array_values(array_filter(
                (array) ($module['forms'] ?? []),
                static fn ($f): bool => is_array($f) && ! self::has($blueprint->formColumns(), (string) ($f['name'] ?? '')),
            ));

            if ($forms !== []) {
                $later[] = ['forms' => $forms] + $module;
            }
        }

        return $later;
    }

    /** 说好以后再加的表单，不算缺项 */
    public static function postponed(Blueprint $blueprint, string $formName): bool
    {
        foreach (self::later($blueprint) as $module) {
            if (self::has($module['forms'], $formName)) {
                return true;
            }
        }

        return false;
    }

    public static function modulePostponed(Blueprint $blueprint, string $moduleKey): bool
    {
        return in_array($moduleKey, array_column(self::later($blueprint), 'module'), true);
    }

    /** 给用户的一句话；没有留到以后的就是空串 */
    public static function sentence(Blueprint $blueprint): string
    {
        $later = self::later($blueprint);
        $count = array_sum(array_map(static fn (array $m): int => count($m['forms']), $later));

        if ($count === 0) {
            return '';
        }

        $names = array_slice(array_map(static fn (array $m): string => '「'.$m['forms'][0]['name'].'」', $later), 0, 2);

        return sprintf(
            '先搭了 %d 张核心表单，还有%s%s可以继续加，直接告诉我就行。',
            count($blueprint->formColumns()),
            implode('', $names),
            $count > count($names) ? '等 '.$count.' 项' : '',
        );
    }

    /** 客户在对话里要加东西时，把这份清单给模型；字段由专家资料在字段阶段补 */
    public static function chatText(Blueprint $blueprint, string $text, int $maxChars = 2800): string
    {
        $later = self::later($blueprint);

        if ($later === [] || preg_match(self::ADDING, $text) !== 1) {
            return '';
        }

        // 和这句话沾边的模块排前面，放不下时先丢不沾边的。「设备巡检」和「设备定期点检」只能按字面的片段去碰
        $said = FormConcept::fold($text);
        $hits = static function (array $module) use ($said): int {
            $names = FormConcept::fold($module['name'].implode('', array_column($module['forms'], 'name')));
            $count = 0;

            for ($i = 0; $i < mb_strlen($said) - 1; $i++) {
                $count += str_contains($names, mb_substr($said, $i, 2)) ? 1 : 0;
            }

            return $count;
        };
        usort($later, static fn (array $a, array $b): int => $hits($b) <=> $hits($a));

        $out = "【第一期没放、可以继续加的内容】客户要加其中的东西时，照这里的名称和类型新增表单，放进对应模块的分组（没有就先建分组），不要另起名字；\n"
            .'客户的说法和清单不完全一样时，挑意思最接近的。括号里写了「先要有」的，目录里还没有就一起加上。没说要加的不要动：';

        foreach ($later as $module) {
            $line = "\n- ".$module['name'].'：'.implode('、', array_map(static function (array $f): string {
                $notes = array_filter([
                    $f['node_type'] === 'flow_form' ? '带审批' : '',
                    ($f['needs'] ?? []) === [] ? '' : '先要有：'.implode('、', $f['needs']),
                ]);

                return $f['name'].($notes === [] ? '' : '（'.implode('，', $notes).'）');
            }, $module['forms']));

            if (mb_strlen($out.$line) > $maxChars) {
                break;
            }

            $out .= $line;
        }

        return $out;
    }

    // ---------- 选表单 ----------

    private function collect(): void
    {
        $listed = array_column($this->modules, null, 'key');

        foreach ($this->pack->modules() as $module) {
            $key = (string) ($module['key'] ?? '');
            $known = $listed[$key] ?? null;
            $selected = $known !== null && ($known['selected'] ?? $known['recommended'] ?? false);

            // 推荐过、客户却取消勾选的：那是他不要，点名和关联都不能把它带回来
            $closed = $known !== null && ! $selected && (($known['recommended'] ?? false) || isset($known['merged_into']));

            if ($closed) {
                continue;
            }

            $priority = self::PRIORITY[(string) ($module['priority'] ?? '')] ?? 15;
            $score = $priority
                + ($this->wish->touches((string) ($known['name'] ?? $module['name'] ?? '')) ? 25 : 0)
                // 没推荐、客户自己勾上的，说明他在意
                + ($selected && ($known['recommended'] ?? null) === false ? 25 : 0);

            foreach ($this->pack->moduleForms($module) as $form) {
                $name = trim((string) ($form['name'] ?? ''));

                if ($name === '') {
                    continue;
                }

                $this->forms[] = [
                    'name' => $name,
                    'module' => $key,
                    'expert' => (int) ($module['expert_id'] ?? $this->leadId),
                    'form' => $form,
                    // 天天要填的排前面，计划、制度、统计往后；同类的按蓝本先后在 spread() 里拉开
                    'score' => $score + FormDuty::weight($name, FormConcept::isFlow($form)) + ($this->wish->touches($name) ? 20 : 0),
                    'named' => $this->wish->names($name),
                    // 没勾的模块只有点名或被关联时才会用到
                    'excluded' => ! $selected || $this->wish->refuses($name),
                ];
            }
        }
    }

    /** 每张表单要关联哪些表单：蓝本写明的照用，没写明的按字段名认 */
    private function link(): void
    {
        $byKey = [];

        foreach ($this->forms as $i => $form) {
            $byKey[(string) ($form['form']['key'] ?? '')] = $i;
        }

        $degree = [];

        foreach ($this->forms as $i => $form) {
            foreach ((array) ($form['form']['fields'] ?? []) as $field) {
                if (! is_array($field) || ! in_array($field['type'] ?? '', ['select_data', 'input_text'], true)) {
                    continue;
                }

                $target = $byKey[(string) ($field['target_form_key'] ?? '-')] ?? $this->targetOf($i, (string) ($field['label'] ?? ''), $field['type'] === 'select_data');

                if ($target !== null && $target !== $i && ! isset($this->needs[$i][$target])) {
                    $this->needs[$i][$target] = $target;
                    $degree[$target] = ($degree[$target] ?? 0) + 1;
                }
            }
        }

        foreach ($degree as $i => $count) {
            $this->forms[$i]['score'] += min(20, $count * 4);
        }

        $this->chain();
        $this->spread();
    }

    /** 被后面的单据记着单号的，是业务链的上游：发货单上有「来源订单号」，说明先要有销售订单 */
    private function chain(): void
    {
        $upstream = [];

        foreach ($this->forms as $i => $form) {
            foreach ((array) ($form['form']['fields'] ?? []) as $field) {
                $short = is_array($field) ? FormDuty::sourceDocument((string) ($field['label'] ?? '')) : null;

                foreach ($short === null ? [] : $this->forms as $j => $candidate) {
                    if ($j !== $i && $candidate['expert'] === $form['expert'] && FormDuty::abbreviates($short, $candidate['name'])) {
                        $upstream[$j][$i] = true;
                    }
                }
            }
        }

        foreach ($upstream as $i => $followers) {
            $this->forms[$i]['score'] += min(12, count($followers) * 6);
        }
    }

    /** 同一个模块里一张比一张靠后，别让一个模块把名额占满，其他模块一张都没有 */
    private function spread(): void
    {
        $byModule = [];

        foreach ($this->forms as $i => $form) {
            $byModule[$form['module']][$i] = $form['score'];
        }

        foreach ($byModule as $scores) {
            arsort($scores);

            foreach (array_keys($scores) as $rank => $i) {
                $this->forms[$i]['score'] -= 8 * $rank;
            }
        }
    }

    private function targetOf(int $self, string $label, bool $isLink): ?int
    {
        $core = (string) preg_replace('/(?:名称|全称)$/u', '', FormConcept::fold($label));
        $core = (string) preg_replace('/^(?:前序阶段|对应|所属|所在|关联|来源|适用|选择|受评|目标|支持|检修|施工|涉及的|发货|收货|入库|出库|调出|调入|隔离|发料|盘点|产品|原)(?=.{2,}$)/u', '', $core);

        if (mb_strlen($core) < 2) {
            return null;
        }

        $best = null;
        $vague = false;

        foreach ($this->forms as $i => $form) {
            $base = FormConcept::base($form['name']);
            $flow = FormConcept::isFlow($form['form']);
            $compound = preg_match('/^'.preg_quote($core, '/').'[与和及、]|[与和及、]'.preg_quote($core, '/').'$/u', $base) === 1;

            // 手填的文本框只认得准的基础资料；关联字段必定有一张对应的表，可以放宽
            if (! $isLink && ($flow || ($base !== $core && ! $compound))) {
                continue;
            }

            $fit = match (true) {
                $base === $core => 0,
                // 「设备」：设备设施台账、特种设备档案都像，同样像的看蓝本里谁在前
                $compound, str_ends_with($base, $core) => 1,
                str_starts_with($base, $core) => $base === FormConcept::fold($form['name']) ? 3 : 1,
                mb_strlen($base) >= 2 && str_ends_with($core, $base) => 4,
                default => null,
            };

            if ($i === $self) {
                // 说的就是自己（客户档案里的「客户名称」）
                if ($fit === 0) {
                    return null;
                }

                // 像自己，又不是正主：特种设备档案的「对应设备」是设备台账，别处没有像样的就算了
                $vague = $vague || $fit === 1;

                continue;
            }

            // 客户没勾的模块，只有认得准时才去动它
            if ($fit === null || ($fit > 1 && $form['excluded'])) {
                continue;
            }

            // 除非说得一字不差，先在自己这位专家的表里找：评价机构的「报告」不是职业病检测报告
            $rank = [$fit === 0 ? 0 : 1, $form['expert'] === $this->forms[$self]['expert'] ? 0 : 1, $fit, $flow ? 1 : 0, mb_strlen($base), $i];

            if ($best === null || $rank < $best) {
                $best = $rank;
            }
        }

        return $best === null || ($vague && $best[2] > 1) ? null : $best[5];
    }

    private function pick(): void
    {
        $max = self::setting('max', 80);
        $order = array_keys($this->forms);
        usort($order, fn (int $a, int $b): int => [$this->forms[$b]['score'], $a] <=> [$this->forms[$a]['score'], $b]);

        foreach ($order as $i) {
            if ($this->forms[$i]['named'] && count($this->picked) < $max) {
                $this->take([$i]);
            }
        }

        // 点名的表单要用到的基础资料也得有；客户说死了张数时只在还有名额时带上
        foreach (array_keys($this->picked) as $i) {
            $extra = $this->closure($i);

            if (count($this->picked) + count($extra) <= ($this->counted() ? $this->limit : $max)) {
                $this->take($extra);
            }
        }

        $this->reserveCustom();

        if ($this->members > 0) {
            $cap = (int) floor($this->limit / ($this->members + 1.5));

            if (! $this->counted() && ! $this->wish->full) {
                $cap = max(self::setting('member_min', 6), min(self::setting('member_max', 10), $cap));
            }

            foreach (array_unique(array_column($this->forms, 'expert')) as $expert) {
                if ($expert !== $this->leadId) {
                    $this->fill($order, $expert, max(1, $cap));
                }
            }
        }

        // 剩下的名额给主专家；客户要完整或自己说了数量时，主专家用不完的再分给大家
        $this->fill($order, $this->leadId, $this->limit);

        if ($this->members === 0 || $this->counted() || $this->wish->full) {
            $this->fill($order, null, $this->limit);
        }

        $this->openModules();
    }

    /** 客户的特例模块不在蓝本里，先给它们留位置 —— 会单独列出来，多半就是他特意提的 */
    private function reserveCustom(): void
    {
        $keys = [];

        foreach ($this->modules as $module) {
            $key = (string) ($module['key'] ?? '');

            if ($key !== '' && ($module['selected'] ?? $module['recommended'] ?? false)
                && array_filter($this->forms, static fn (array $f): bool => $f['module'] === $key) === []) {
                $keys[] = $key;
            }
        }

        $room = max(0, $this->limit - count($this->picked));
        $each = $keys === [] ? 0 : max(1, min(self::setting('custom_module', 3), intdiv($room * 2, count($keys) * 3)));

        foreach ($keys as $key) {
            $take = min($each, $room);

            if ($take > 0) {
                $this->custom[$key] = $take;
                $room -= $take;
            }
        }
    }

    /** @param  array<int, int>  $order */
    private function fill(array $order, ?int $expert, int $quota): void
    {
        foreach ($order as $i) {
            $form = $this->forms[$i];

            if (isset($this->picked[$i]) || $form['excluded'] || ($expert !== null && $form['expert'] !== $expert)) {
                continue;
            }

            $group = [$i, ...$this->closure($i)];
            $own = count(array_filter($group, fn (int $g): bool => $this->forms[$g]['expert'] === $form['expert']));

            // 带上关联的资料放不下就换下一张，不能只放一半
            if ($this->total() + count($group) <= $this->limit && ($expert === null || ($this->used[$expert] ?? 0) + $own <= $quota)) {
                $this->take($group);
            }
        }
    }

    /** @return array<int, int> 这张表单直接和间接要关联、还没选上的表单 */
    private function closure(int $start): array
    {
        $found = [];
        $queue = [$start];

        while ($queue !== []) {
            foreach ($this->needs[array_shift($queue)] ?? [] as $next) {
                if ($next !== $start && ! isset($found[$next]) && ! isset($this->picked[$next])) {
                    $found[$next] = $next;
                    $queue[] = $next;
                }
            }
        }

        return array_values($found);
    }

    /** @param  array<int, int>  $indexes */
    private function take(array $indexes): void
    {
        foreach ($indexes as $i) {
            if (! isset($this->picked[$i])) {
                $this->picked[$i] = true;
                $this->used[$this->forms[$i]['expert']] = ($this->used[$this->forms[$i]['expert']] ?? 0) + 1;
            }
        }
    }

    private function total(): int
    {
        return count($this->picked) + array_sum($this->custom);
    }

    private function openModules(): void
    {
        foreach (array_keys($this->picked) as $i) {
            $key = $this->forms[$i]['module'];
            $at = array_search($key, array_column($this->modules, 'key'), true);

            if ($at !== false) {
                $this->modules[$at]['selected'] = true;

                continue;
            }

            $module = $this->pack->module($key) ?? [];
            $this->modules[] = [
                'key' => $key,
                'name' => mb_substr((string) ($module['name'] ?? $key), 0, 30),
                'description' => mb_substr((string) ($module['purpose'] ?? ''), 0, 120),
                'recommended' => true,
                'selected' => true,
            ] + ($this->members > 0 ? ['expert_id' => $module['expert_id'] ?? null, 'expert_name' => $module['expert_name'] ?? null] : []);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $columns  最后留下的目录
     * @param  array<int, array<string, mixed>>  $extra  模型给了但没放进来的
     * @return array<int, array<string, mixed>>
     */
    private function leftover(array $columns, array $extra): array
    {
        $built = array_values(array_filter($columns, self::isForm(...)));
        $later = [];
        $order = array_keys(array_filter($this->forms, static fn (array $f): bool => ! $f['excluded']));
        usort($order, fn (int $a, int $b): int => [$this->forms[$b]['score'], $a] <=> [$this->forms[$a]['score'], $b]);

        foreach ($order as $i) {
            $form = $this->forms[$i];

            // 计划里有、模型没给的也记下：客户随时可以要回来
            if (! self::has($built, $form['name'])) {
                $needs = array_filter($this->closure($i), fn (int $n): bool => ! self::has($built, $this->forms[$n]['name']));
                $later[$form['module']][] = [
                    'name' => $form['name'],
                    'node_type' => FormConcept::isFlow($form['form']) ? 'flow_form' : 'form',
                    'purpose' => mb_substr(trim((string) ($form['form']['purpose'] ?? '')), 0, 120),
                    'needs' => array_values(array_map(fn (int $n): string => $this->forms[$n]['name'], $needs)),
                ];
            }
        }

        foreach ($extra as $column) {
            // 通用模式的这几项是模型自由写的，类型不对的值当没写，别让整个目录跟着失败
            $column = array_filter($column, is_scalar(...));
            $module = (string) ($column['module'] ?? '');
            $name = mb_substr(trim((string) ($column['name'] ?? '')), 0, 20);

            if ($name !== '' && ! self::has($built, $name) && ! self::has(array_merge(...array_values($later)), $name) && ! $this->wish->refuses($name)) {
                $later[$module][] = [
                    'name' => $name,
                    'node_type' => ($column['node_type'] ?? '') === 'flow_form' ? 'flow_form' : 'form',
                    'purpose' => mb_substr(trim((string) ($column['purpose'] ?? '')), 0, 120),
                    'needs' => [],
                ];
            }
        }

        $listed = array_column($this->modules, null, 'key');
        $result = [];

        foreach ($later as $key => $forms) {
            $result[] = [
                'module' => (string) $key,
                'name' => (string) ($listed[$key]['name'] ?? $this->pack->module((string) $key)['name'] ?? '其他'),
                'expert_id' => $listed[$key]['expert_id'] ?? null,
                'forms' => $forms,
            ];
        }

        return $result;
    }

    /** @param  array<int, array<string, mixed>>  $forms */
    private static function has(array $forms, string $name): bool
    {
        foreach ($forms as $form) {
            if (FormConcept::same(['name' => $form['name'] ?? ''], ['name' => $name])) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $column */
    private static function isForm(array $column): bool
    {
        return in_array($column['node_type'] ?? '', ['form', 'flow_form'], true);
    }

    private static function setting(string $key, int $default): int
    {
        return max(1, (int) config('ai_generation.outline_phase.'.$key, $default));
    }
}
