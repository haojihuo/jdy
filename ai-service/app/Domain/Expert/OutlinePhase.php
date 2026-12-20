<?php

namespace App\Domain\Expert;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Stages\ClarifyService;
use App\Models\AiGenSession;

/**
 * 目录规模：这一次放哪些表单，其余记成「可以继续加的内容」（蓝图的 later）。
 *
 * 分三档（product/45）：要「一套系统」时按行业完整体系建（标准档，40~60 张）；说了「完整 / 全部」
 * 时蓝本全建（完整档，封顶 80）；要一张表、一个小工具，或客户在确认卡上选了精简时只放核心（精简档，15 张）。
 * 客户自己说了张数时以他为准。几份蓝本加起来上百张时仍然封顶，不会再出 112 张那种目录。
 * 放哪些由规则定：客户点名的一定在，再按蓝本的核心程度和客户提到的往下排；
 * 选中一张表单就把它要关联的基础资料一起带上，关联不会指向没建的表。
 *
 * 只影响新规划的目录。已经出好的目录、老向导不经过这里；客户手工改目录也不裁。
 */
final class OutlinePhase
{
    private const PRIORITY = ['core' => 30, 'recommended' => 15, 'optional' => 10];

    public const SIZES = ['lite', 'standard', 'full'];

    /** 有专家资料、蓝本又这么多张时，话里看不出规模也按标准档建 */
    private const BIG_PACK = 30;

    /** 通用模式一次调用铺完整棵树最多放心给几张；再多就一个模块一次调用，免得被截断（S7） */
    public const ONE_CALL_MAX = 20;

    /** 话里带这些字才把「可以继续加的内容」给模型看，改个字段名用不着 */
    private const ADDING = '/加|补|增|新建|还要|还需|还差|继续|剩下|其余|其他|第二期|下一期|二期|也要|也做|做上|搭上/u';

    /** @var array<int, array{name: string, module: string, expert: int, form: array<string, mixed>, score: int, named: bool, excluded: bool, refused: bool}> */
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

    /** W3：追问卡上客户没选的那几类（硬约束，见 AnswerLimits） */
    private ?AnswerLimits $answerLimits = null;

    /**
     * 狠测 K2：追问卡上「你们主要做哪几类刀具」没点选，客户在原话里说了「钻头、丝锥和立铣刀」—— 原话就是答案。
     * out = 没说的那几类（选项里的业务词），said = 说了的。
     *
     * @var array{out: list<string>, said: list<string>}
     */
    private array $spoken = ['out' => [], 'said' => []];

    /** @var list<string> 因为原话 / 「就记缺陷」没建的表单，告诉客户用 */
    private array $skipped = [];

    /** @var list<string> 小团队：天天填的单子没挂审批 */
    private array $unflowed = [];

    public readonly int $limit;

    /** 这一次按哪一档：lite / standard / full；客户说了数量时也有档（用来定措辞和每位子专家的名额） */
    public readonly string $size;

    private function __construct(
        private readonly KnowledgePack $pack,
        private readonly UserWish $wish,
        array $modules,
        private readonly int $leadId,
        private readonly int $members,
        private readonly ?string $chosen,
    ) {
        $this->modules = $modules;
    }

    /**
     * @param  string|null  $size  客户在目录确认卡上选的档；null = 按原话和上一次选的（蓝图 outline_scale）
     */
    public static function plan(AiGenSession $session, Blueprint $blueprint, KnowledgePack $pack, ?UserWish $wish = null, ?string $size = null): self
    {
        $roster = ExpertTeam::roster($session);
        $lead = ExpertTeam::lead($session)['expert_id'] ?? 0;
        $size = in_array($size, self::SIZES, true) ? $size : self::chosenSize($blueprint);
        $plan = new self($pack, $wish ?? UserWish::of($session, $blueprint), $blueprint->modules(), (int) $lead, count($roster) > 1 ? count(ExpertTeam::members($session)) : 0, $size);
        $plan->answerLimits = AnswerLimits::of($blueprint, (string) $session->intent_text);
        $plan->spoken = self::spokenAnswers($pack, $plan->wish, ClarifyService::chosenByUser($blueprint)['options']);
        $plan->collect();
        $plan->decide();
        $plan->link();
        $plan->pick();

        return $plan;
    }

    /** 客户上一次在确认卡上选的档；没选过是 null */
    public static function chosenSize(Blueprint $blueprint): ?string
    {
        $size = $blueprint->get('outline_scale.chosen');

        return in_array($size, self::SIZES, true) ? $size : null;
    }

    /**
     * 这一次总共放几张。
     *
     * @param  int  $baseline  勾选模块里的蓝本表单数（核心 + 推荐 + 客户自己勾的）；没有专家资料是 0
     * @param  string  $size  lite / standard / full
     */
    public static function limitFor(UserWish $wish, bool $team, int $baseline = 0, string $size = 'lite'): int
    {
        $max = self::setting('max', 80);
        $standard = self::standardLimit($baseline);

        if ($wish->count !== null) {
            return match ($wish->countMode) {
                // 「40 张起步」：至少 40，蓝本更多时照蓝本往上补
                'floor' => min(max($wish->count, $standard), $max),
                'cap' => min($wish->count, $standard),
                default => min($wish->count, $max),
            };
        }

        return match ($size) {
            'full' => $max,
            'standard' => min($standard, $max),
            default => min($team ? self::setting('team', 40) : self::setting('lite', self::setting('single', 15)), $max),
        };
    }

    /** 标准档：蓝本里勾上的都建，夹在 40~60；没有专家资料时取下限 */
    public static function standardLimit(int $baseline): int
    {
        $min = self::setting('standard_min', 40);

        return max($min, min($baseline, self::setting('standard_max', 60)));
    }

    /** 话里看不出规模：有大蓝本（≥30 张）的按标准档，否则精简 */
    public static function sizeFor(UserWish $wish, int $packForms, ?string $chosen = null): string
    {
        if ($chosen !== null && in_array($chosen, self::SIZES, true)) {
            return $chosen;
        }

        return $wish->size ?? ($packForms >= self::BIG_PACK ? 'standard' : 'lite');
    }

    /** 客户的话照数（「就要 N 张」） */
    public function exact(): bool
    {
        return $this->wish->count !== null && $this->wish->countMode === 'exact';
    }

    /** 「N 张起步」「最多 N 张」：返回 [模式, N]；照数或没说是 null */
    public function bound(): ?array
    {
        return $this->wish->count !== null && $this->wish->countMode !== 'exact' ? [$this->wish->countMode, $this->wish->count] : null;
    }

    /** 没有专家资料、又要按体系建这么多张：一个模块一次调用 */
    public function needsModuleCalls(): bool
    {
        return $this->broad() && $this->limit > self::ONE_CALL_MAX;
    }

    /** 按行业体系建（标准 / 完整档，或「N 张起步」）：提示词恢复「每模块 3~8 张、蓝本一张不能少」 */
    public function broad(): bool
    {
        return ! $this->exact() && $this->size !== 'lite';
    }

    private function decide(): void
    {
        $baseline = count(array_filter($this->forms, static fn (array $f): bool => ! $f['excluded']));
        $this->size = self::sizeFor($this->wish, count($this->forms), $this->chosen);
        $limit = self::limitFor($this->wish, $this->members > 0, $baseline, $this->size);

        // 通用模式没有蓝本：标准档每个模块 3~6 张，三个模块就不该凑到 40 张
        if ($this->forms === [] && $this->size !== 'lite' && $this->wish->count === null) {
            $modules = count(array_filter($this->modules, static fn (array $m): bool => (bool) ($m['selected'] ?? $m['recommended'] ?? false)));
            $limit = min($limit, max(1, $modules) * (self::setting('generic_module', 6) + ($this->size === 'full' ? 2 : 0)));
        }

        $this->limit = $limit;

        // 完整档：蓝本里默认没勾的可选模块也建（危险化学品管理这类）；客户取消勾选的、说了不要的仍然不碰
        if ($this->size === 'full' && ! $this->exact()) {
            foreach ($this->forms as $i => $form) {
                $this->forms[$i]['excluded'] = $form['refused'];
            }
        }
    }

    /**
     * 这一档打算建的表单（客户特例模块按名额占位），确认卡上预估页面数用。
     *
     * @return list<array{name: string, module: string, key: string}>
     */
    public function planned(): array
    {
        $out = [];

        foreach (array_keys($this->picked) as $i) {
            $out[] = ['name' => $this->forms[$i]['name'], 'module' => $this->forms[$i]['module'], 'key' => (string) ($this->forms[$i]['form']['key'] ?? '')];
        }

        foreach ($this->custom as $module => $count) {
            for ($j = 1; $j <= $count; $j++) {
                $out[] = ['name' => $module.' #'.$j, 'module' => (string) $module, 'key' => ''];
            }
        }

        return $out;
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

    /** 客户自己说死了张数（「就要 N 张」）：清单只是参考，以他的原话为准。「N 张起步 / 最多 N 张」不算 */
    public function counted(): bool
    {
        return $this->exact();
    }

    /**
     * 模型多给了就收回到限额以内：点名的、计划里的留下，多出来的记进以后再加。
     *
     * @param  array<int, array<string, mixed>>  $columns  规整过的目录
     * @return array{columns: array<int, array<string, mixed>>, later: array<int, array<string, mixed>>}
     */
    public function settle(array $columns, array $suggested = []): array
    {
        $columns = $this->hold($columns);
        // 复测 F12（HK12）：首版目录两张同名「出库单」（一张挂在「库存台账与流水」下）——一模一样的名字只留第一张
        $names = [];
        $twins = [];
        foreach ($columns as $i => $column) {
            if (self::isForm($column)) {
                $n = trim((string) ($column['name'] ?? ''));
                if ($n !== '' && isset($names[$n])) {
                    $twins[] = $column;
                    unset($columns[$i]);
                } else {
                    $names[$n] = true;
                }
            }
        }
        $columns = array_values($columns);
        $ranked = [];
        $seen = [];

        foreach ($columns as $i => $column) {
            if (! self::isForm($column)) {
                continue;
            }

            $module = (string) ($column['module'] ?? '');
            $planned = array_filter($this->forms($module), static fn (array $f): bool => FormConcept::same($f, $column)) !== [];
            // 复测 F17（HK17 · B-G2）：名额有限时，客户话里说到的（「印完质检」→「印后质检记录」）排在客户没提的计划表单（物料档案）前面
            // 复测 F18（HK18 · B-G1）：只在引号里的字段名 / 选项里出现（「订单里得有「花材品种」」）不算说到了这张表，排在正文里说到的（「退款满两千…」）后面
            $rank = $this->wish->names((string) $column['name']) ? 0 : ($this->mentionedScore((string) $column['name']) === 2 ? 1 : ($planned || $this->mentionedScore((string) $column['name']) === 1 ? 2 : 3));
            // 复测 F12（HK12）：「组织与工厂」「权限角色」这类平台自带的骨架表，客户没点名就排最后（名额有限时先让给业务主档，比如物料档案）
            if ($rank > 0 && preg_match('/组织|权限|角色|账号|工厂档案|法人/u', (string) $column['name'].' '.(string) ($this->moduleName($module))) === 1) {
                $rank = 4;
            }
            $ranked[$i] = [$rank, $seen[$module] = ($seen[$module] ?? 0) + 1, $i];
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
        // 复测 F8 · K2：「表别太多，十张以内」是上限，计划里的也不能把它撑破；只有客户自己点名的表单能超
        $capped = $this->wish->count !== null && $this->wish->countMode === 'cap';
        $due = $this->counted() || $capped ? $named : count(array_filter($ranked, static fn (array $r): bool => $r[0] < 3));
        unset($twins);
        $keep = min(max($this->limit, $due), self::setting('max', 80));
        $cut = array_slice(array_keys($ranked), $keep);
        $dropped = array_map(static fn (int $i): array => $columns[$i], $cut);
        $columns = array_values(array_diff_key($columns, array_flip($cut)));
        $parents = array_flip(array_filter(array_map(static fn (array $c): string => (string) ($c['parent_key'] ?? ''), $columns)));
        $columns = array_values(array_filter($columns, static fn (array $c): bool => self::isForm($c) || isset($parents[(string) ($c['key'] ?? '')])));
        // 复测 F17（会话 97 自检）：模块没排上、但那张表挂在别的模块下建了（「返工单」挂在「生产执行」下），不能说「没建」
        $built = array_map(static fn (array $c): string => trim((string) ($c['name'] ?? '')), array_filter($columns, [self::class, 'isForm']));
        $this->squeezed = array_values(array_filter($this->squeezed, static function (string $n) use ($built): bool {
            foreach ($built as $b) {
                if ($n !== '' && $b !== '' && ($b === $n || str_contains($b, $n) || str_contains($n, $b))) {
                    return false;
                }
            }

            return true;
        }));

        return ['columns' => $columns, 'later' => $this->leftover($columns, [...$dropped, ...$suggested])];
    }

    private function moduleName(string $key): string
    {
        foreach ($this->modules as $m) {
            if (is_array($m) && (string) ($m['key'] ?? '') === $key) {
                return (string) ($m['name'] ?? '');
            }
        }

        return '';
    }

    /**
     * 狠测 K2 / P1：模型给回来的目录也按原话裁 ——
     *  - 原话说了只做哪几类（「钻头、丝锥和立铣刀」）、「测试就记记缺陷」：没说的那几类不建；
     *  - 小厂 / 二十来人 / 别搞太复杂：任务、工时、缺陷这类天天填的单子不挂审批（客户话里点名要审批的除外）。
     *
     * @param  array<int, array<string, mixed>>  $columns
     * @return array<int, array<string, mixed>>
     */
    private function hold(array $columns): array
    {
        $groups = [];
        foreach ($columns as $c) {
            $groups[(string) ($c['key'] ?? '')] = (string) ($c['name'] ?? '');
        }
        $listed = array_column($this->modules, 'name', 'key');
        $kept = [];

        foreach ($columns as $column) {
            if (! self::isForm($column)) {
                $kept[] = $column;

                continue;
            }

            $name = (string) ($column['name'] ?? '');
            $module = (string) ($listed[(string) ($column['module'] ?? '')] ?? $groups[(string) ($column['parent_key'] ?? '')] ?? '');

            if (! $this->wish->names($name) && ($this->spokenRefuses($name) || $this->wish->narrowedOut($name, $module))) {
                $this->skipped[] = $name;

                continue;
            }

            if ($this->wish->small && ($column['node_type'] ?? '') === 'flow_form' && self::dailyRecord($name) && ! $this->wantsApproval($name)) {
                $column['node_type'] = 'form';
                $this->unflowed[] = $name;
            }

            $kept[] = $column;
        }

        $this->skipped = array_values(array_unique($this->skipped));
        $this->unflowed = array_values(array_unique($this->unflowed));

        if (count(array_filter($kept, self::isForm(...))) === 0) {
            return $columns;   // 一张都不剩就不裁
        }

        $parents = array_flip(array_filter(array_map(static fn (array $c): string => (string) ($c['parent_key'] ?? ''), $kept)));
        $hadChildren = array_flip(array_filter(array_map(static fn (array $c): string => (string) ($c['parent_key'] ?? ''), $columns)));

        // 裁空了的分组一起去掉
        return array_values(array_filter($kept, static fn (array $c): bool => self::isForm($c) || ($c['node_type'] ?? '') !== 'group'
            || ! isset($hadChildren[(string) ($c['key'] ?? '')]) || isset($parents[(string) ($c['key'] ?? '')])));
    }

    /** 天天、人人都要填的记录：任务、工时、缺陷、日报、巡检……（立项、变更、验收、回款、费用这类该批的不算） */
    private static function dailyRecord(string $name): bool
    {
        return preg_match('/任务|工时|缺陷|日报|周报|日志|报工|巡检|点检|站会|会议|反馈|问题单|记录/u', $name) === 1
            && preg_match('/立项|变更|验收|回款|付款|收款|合同|报销|费用|预算|采购|请假|结项|撤项|暂停|申请|审批|处置|让步|放行|发布/u', $name) !== 1;
    }

    /** 客户话里说了这张单要审批 / 要谁批 */
    private function wantsApproval(string $name): bool
    {
        $base = FormConcept::base($name);

        foreach (array_unique([$name, $base]) as $n) {
            if (mb_strlen($n) >= 2 && $this->wish->says($n) && preg_match('/'.preg_quote($n, '/').'[^，。；\n]{0,8}(审批|审核|批一下|要批|签字确认)/u', $this->wishText()) === 1) {
                return true;
            }
        }

        return false;
    }

    private function wishText(): string
    {
        return $this->wish->plainText();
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

    /** 给用户的一句话；没有留到以后的、也不是按行业体系建的就是空串 */
    public static function sentence(Blueprint $blueprint): string
    {
        $later = self::later($blueprint);
        $count = array_sum(array_map(static fn (array $m): int => count($m['forms']), $later));
        $scale = (array) ($blueprint->get('outline_scale') ?? []);
        $broad = in_array($scale['size'] ?? '', ['standard', 'full'], true);
        $names = array_slice(array_map(static fn (array $m): string => '「'.$m['forms'][0]['name'].'」', $later), 0, 2);
        $more = $count === 0 ? '' : sprintf('还有%s%s可以继续加，直接告诉我就行。', implode('', $names), $count > count($names) ? '等 '.$count.' 项' : '');
        $why = trim((string) ($scale['reason'] ?? ''));
        $note = trim((string) ($scale['note'] ?? ''));

        return trim(self::scaleSentence($blueprint, $later, $count, $scale, $broad, $more, $why).($note === '' ? '' : ' '.$note));
    }

    private static function scaleSentence(Blueprint $blueprint, array $later, int $count, array $scale, bool $broad, string $more, string $why): string
    {
        if ($broad) {
            $pages = (int) ($scale['pages'] ?? 0);

            return sprintf(
                '按%s的完整体系搭了 %d 张表单%s。',
                trim((string) ($scale['industry'] ?? '')) !== '' ? $scale['industry'] : '行业',
                count($blueprint->formColumns()),
                $pages > count($blueprint->formColumns()) ? '，生成后连同看板和统计页约 '.$pages.' 个页面' : '',
            ).$more;
        }

        if ($count === 0) {
            return $why === '' ? '' : $why.'。';
        }

        return ($why === '' ? '' : $why.'，').sprintf('先搭了 %d 张核心表单，', count($blueprint->formColumns())).$more;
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

                if ($selected && ! $this->wish->names($name) && ($this->spokenRefuses($name) || $this->wish->narrowedOut($name, (string) ($module['name'] ?? '')))) {
                    $this->skipped[] = $name;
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
                    'excluded' => ! $selected || $this->wish->refuses($name) || $this->answerRefuses($name, (string) ($module['name'] ?? '')),
                    // 追问时没选的那类，和客户说了不要一样：完整档、关联都不能把它带回来（点名要的除外）
                    'refused' => $this->wish->refuses($name) || $this->answerRefuses($name, (string) ($module['name'] ?? '')),
                ];
            }
        }
    }

    private function answerRefuses(string $name, string $moduleName = ''): bool
    {
        if ($this->wish->names($name)) {
            return false;
        }

        return ($this->answerLimits !== null && $this->answerLimits->excludes($name) !== null)
            || $this->spokenRefuses($name)
            || $this->wish->narrowedOut($name, $moduleName);
    }

    /** 原话里说了几类、这张表是没说的那类（名字里带了说过的那类的，不算） */
    private function spokenRefuses(string $name): bool
    {
        foreach ($this->spoken['said'] as $term) {
            if (mb_strpos($name, $term) !== false) {
                return false;
            }
        }

        foreach ($this->spoken['out'] as $term) {
            if (mb_strpos($name, $term) !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * 专家追问库里的多选题（「你们主要做哪几类刀具」）：客户没在卡上点，却在原话里说了其中几样 → 没说的那几样不建。
     * 卡上点过这道题的照卡上的来（AnswerLimits 管）；一样都没说、或者全说了，不算限定。
     *
     * @param  list<string>  $picked  客户在卡上亲手选的选项文字
     * @return array{out: list<string>, said: list<string>}
     */
    public static function spokenAnswers(KnowledgePack $pack, UserWish $wish, array $picked = []): array
    {
        $out = [];
        $said = [];

        if ($wish->full) {
            return ['out' => [], 'said' => []];
        }

        foreach ($pack->questions() as $question) {
            if (($question['type'] ?? '') !== 'multiple') {
                continue;
            }

            $options = array_values(array_filter(array_map(
                static fn ($o): string => is_array($o) ? (string) ($o['label'] ?? '') : (string) $o,
                is_array($question['options'] ?? null) ? $question['options'] : [],
            )));

            if ($options === [] || array_intersect($options, $picked) !== []) {
                continue;
            }

            // 只认按品类分表的题（至少两样选项各有一张以它命名的表单）；「有什么检测设备」这类题不定建哪些表
            $named = 0;
            foreach ($options as $label) {
                $main = self::optionTerms($label)[0] ?? '';
                foreach ($main === '' ? [] : $pack->forms() as $form) {
                    if (mb_strpos((string) ($form['name'] ?? ''), $main) !== false) {
                        $named++;
                        break;
                    }
                }
            }
            if ($named < 2) {
                continue;
            }

            $hit = [];
            $miss = [];

            foreach ($options as $label) {
                $variants = self::optionTerms($label);

                if ($variants === []) {
                    continue;
                }

                $mentioned = array_filter($variants, static fn (string $v): bool => $wish->says($v));

                if ($mentioned !== []) {
                    $hit = [...$hit, ...$variants];
                } else {
                    $miss[] = $variants;
                }
            }

            if ($hit === [] || $miss === []) {
                continue;
            }

            $said = [...$said, ...$hit];
            $out = [...$out, ...array_merge(...$miss)];
        }

        // 说过的那类的叫法不能拿来排除（「其他铣刀」的「铣刀」也在「立铣刀」里）
        $said = array_values(array_unique($said));
        $out = array_values(array_filter(array_unique($out), static function (string $t) use ($said): bool {
            foreach ($said as $s) {
                if (str_contains($s, $t) || str_contains($t, $s)) {
                    return false;
                }
            }

            return true;
        }));

        return ['out' => $out, 'said' => $said];
    }

    /** 选项 → 业务词：「丝锥（含挤压丝锥）」→ 丝锥；「齿轮滚刀」→ 齿轮滚刀、滚刀；「其他…」「不做…」不算 */
    private static function optionTerms(string $label): array
    {
        $t = trim((string) preg_replace('/[（(][^）)]*[）)]/u', '', $label));

        if ($t === '' || preg_match('/^(其他|其它|不|没|无|都|全部)|[，,]/u', $t) === 1 || mb_strlen($t) > 8) {
            return [];
        }

        $terms = [$t];

        // 客户常说简称：「滚刀」「刀片」「超硬」「铣刀」（立铣刀）
        if (mb_strlen($t) >= 3) {
            $tail = mb_substr($t, -2);
            if (! in_array($tail, ['刀具', '工具', '零件', '产品', '设备', '材料'], true)) {
                $terms[] = $tail;
            }
        }
        if (mb_strlen($t) >= 4) {
            $head = (string) preg_replace('/(刀具|工具|产品)$/u', '', $t);
            if ($head !== $t && mb_strlen($head) >= 2) {
                $terms[] = $head;
            }
        }

        return array_values(array_unique($terms));
    }

    /** 狠测 P1：因为「小厂 / 二十来人 / 别搞太复杂」按精简档建（客户没在卡上另选） */
    public function keptSmall(): bool
    {
        return $this->wish->small && $this->size === 'lite' && $this->chosen === null && ! $this->exact();
    }

    /** 复测 F5 · G6：按精简版搭的理由，只引客户原话里认出「小」的那几个字 */
    public function smallReason(): string
    {
        $said = $this->wish->smallSaid;

        return $said !== '' ? '您提到「'.mb_substr($said, 0, 20).'」，先按精简版搭，要更全随时说' : '先按精简版搭，要更全随时说';
    }

    /** 这次因为客户的原话少建了什么、哪些单子没挂审批：目录回复里说一声 */
    public function note(): string
    {
        $parts = [];

        if ($this->skipped !== []) {
            $parts[] = '按您说的范围，「'.implode('」「', array_slice($this->skipped, 0, 6)).'」'.(count($this->skipped) > 6 ? '等 '.count($this->skipped).' 张' : '').'没有建，要的话说一声';
        }

        if ($this->unflowed !== []) {
            $parts[] = '「'.implode('」「', array_slice($this->unflowed, 0, 5)).'」是天天要填的，先不挂审批，用起来轻；要审批说一声';
        }

        if ($this->squeezed !== []) {
            $parts[] = '您说到的「'.implode('」「', array_slice($this->squeezed, 0, 4)).'」，在您说的 '.$this->limit.' 张里放不下，这次没建；要的话跟我说「加上'.$this->squeezed[0].'」，或者把张数放宽';
        }

        return $parts === [] ? '' : implode('；', $parts).'。';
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

        // 复测 F17（HK17 · S-B1 / B-G2）：客户说死了张数时，他话里说到的那几样（「印完质检…」→「印后质检记录」模块）先占名额，
        // 点名表单要用的基础资料（物料档案）只在还有名额时带上——以前反过来，客户要的质检表被客户没要的物料档案顶掉了
        if ($this->counted()) {
            $this->reserveCustom();
        }

        // 点名的表单要用到的基础资料也得有；客户说死了张数时只在还有名额时带上
        foreach (array_keys($this->picked) as $i) {
            $extra = $this->closure($i);

            if (($this->counted() ? $this->total() : count($this->picked)) + count($extra) <= ($this->counted() ? $this->limit : $max)) {
                $this->take($extra);
            }
        }

        if (! $this->counted()) {
            $this->reserveCustom();
        }

        if ($this->members > 0) {
            $cap = (int) floor($this->limit / ($this->members + 1.5));

            if (! $this->counted() && $this->size !== 'full') {
                $cap = $this->size === 'lite'
                    ? max(self::setting('member_min', 6), min(self::setting('member_max', 10), $cap))
                    : max(self::setting('member_min_standard', 8), min(self::setting('member_max_standard', 14), $cap));
            }

            foreach (array_unique(array_column($this->forms, 'expert')) as $expert) {
                if ($expert !== $this->leadId) {
                    $this->fill($order, $expert, max(1, $cap));
                }
            }
        }

        // 剩下的名额给主专家；客户要完整或自己说了数量时，主专家用不完的再分给大家
        $this->fill($order, $this->leadId, $this->limit);

        if ($this->members === 0 || $this->counted() || $this->size === 'full' || $this->bound() !== null) {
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

        // 复测 F17：客户话里说到的模块排前面（名额不够时先给它们）
        // 复测 F18（HK18 · B-G1）：正文里说到的（带审批 / 规则要求的「退款」）先于只在引号字段名里出现的（「花材品种」）
        usort($keys, fn (string $a, string $b): int => $this->mentionedScore($this->moduleName($b)) <=> $this->mentionedScore($this->moduleName($a)));
        $room = max(0, $this->limit - count($this->picked));
        // 没有专家资料（通用模式）按行业体系建时，名额就是给这些模块的：每个 3~6 张、合计到限额
        $generic = $this->forms === [] && $this->broad();
        $each = $keys === [] ? 0 : ($generic
            ? max(1, min(self::setting('generic_module', 6) + ($this->size === 'full' ? 2 : 0), intdiv($room, count($keys))))
            : max(1, min(self::setting('custom_module', 3), intdiv($room * 2, count($keys) * 3))));

        foreach ($keys as $key) {
            $take = min($each, $room);

            if ($take > 0) {
                $this->custom[$key] = $take;
                $room -= $take;
            } elseif ($this->counted() && $this->mentioned($key)) {
                // 复测 F17（HK17 · B-G2）：客户说到了、名额却不够的，照实告诉他（不悄悄换成别的表）
                $this->squeezed[] = $this->moduleName($key);
            }
        }
    }

    /** @var list<string> 复测 F17：客户说到了、但张数名额不够没建的模块 */
    private array $squeezed = [];

    /** 复测 F17：客户原话里说到了这个模块（模块名里有一个不泛的两字词出现在原话里：「印后质检记录」↔「印完质检」） */
    private function mentioned(string $key): bool
    {
        return $this->mentionedText($this->moduleName($key));
    }

    private function mentionedText(string $name): bool
    {
        return $this->mentionedScore($name) > 0;
    }

    /**
     * 复测 F18（HK18 · B-G1）：客户话里说到这个名字的程度——2 = 正文里说到；1 = 只在引号里（「花材品种」是点名的字段名）；0 = 没说到。
     */
    private function mentionedScore(string $name): int
    {
        $said = $this->wishText();
        if ($name === '' || $said === '') {
            return 0;
        }
        $outside = $this->wish->textOutsideQuotes();
        $chars = mb_str_split((string) preg_replace('/[^\x{4e00}-\x{9fa5}]/u', '', $name));
        $score = 0;
        for ($i = 0; $i + 1 < count($chars); $i++) {
            $bi = $chars[$i].$chars[$i + 1];
            if (in_array($bi, ['记录', '管理', '登记', '档案', '申请', '信息', '台账', '清单', '统计', '资料', '基础', '执行', '单据', '日常', '业务'], true)) {
                continue;
            }
            if (str_contains($outside, $bi)) {
                return 2;
            }
            if (str_contains($said, $bi)) {
                $score = 1;
            }
        }

        return $score;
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
                // 客户说了不要的（含追问时没选的那类）关联也不带回来
                if ($next !== $start && ! isset($found[$next]) && ! isset($this->picked[$next]) && ! $this->forms[$next]['refused']) {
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
