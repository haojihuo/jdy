<?php

namespace App\Domain\CubeBuild\Plan;

use App\Billing\QuotaService;
use App\Domain\CubeBuild\Contracts\CubePlanner;
use App\Domain\CubeBuild\Contracts\PlanChunk;
use App\Domain\CubeBuild\Contracts\ReplanResult;
use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeStep;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Rules\RuleService;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 把蓝图拆成鼠标步骤（契约 37 · 6.11、6.13）。
 *
 * 顺序：空分组 → 被引用的基础资料 → 业务表单 → 互相关联的补存 → 审批流。
 * 图纸画好一张就能出一张；同样的图纸和同样的现状，两次结果一样。不调模型。
 */
final class BlueprintCubePlanner implements CubePlanner
{
    /** 一次最多给几批：够页面跑一阵，又不让一个请求写几千行 */
    private const CHUNK = 8;

    /** 同一张表单最多补存几次，防止来回补 */
    private const MAX_RESAVES = 5;

    /** 一批最多写几步（后台上限 400）。特别大的表单分两次存，免得整张被拒 */
    private const MAX_STEPS = 380;

    public function __construct(
        private readonly BlueprintRepository $blueprints,
        private readonly PipelineService $pipeline,
        private readonly RuleService $rules,
        private readonly QuotaService $quota,
    ) {}

    public function preview(AiGenSession $session, array $snapshot): array
    {
        $blueprint = $this->blueprints->latest($session);
        $drawing = new Drawing($blueprint);
        $system = (int) ($snapshot['system']['id'] ?? 0);
        $history = History::load($drawing, $snapshot, $session->id, $system, null);
        $adopted = array_map(static fn (FormState $s): bool => $s->human, $history->forms);
        $rules = new RuleBasis($this->rules->effective((int) $session->company_id));
        $done = $this->pipeline->isPipelineDone($session);
        $notes = new Notes;

        $forms = [];
        $flows = [];
        $toDraw = 0;

        foreach ($drawing->formKeys() as $key) {
            $state = $history->forms[$key];
            if ($adopted[$key]) {
                $notes->add('系统里已经有'.Text::short($state->name).'，直接引用，不重建也不改它。');

                continue;
            }
            if ($state->gone) {
                $notes->add('表单'.Text::short($state->name).'您删掉或撤回过，这次不再建。');

                continue;
            }
            $drawn = $drawing->drawn($key);
            $toDraw += $drawn || $done ? 0 : 1;
            if (! $drawn && $done) {
                $notes->add('表单'.Text::short($state->name).($drawing->unbuildable($key) ? '里没有鼠标放得上的字段，这次不搭；请在设计器里手工做。' : '的图纸没画成，这次搭不了；请在对话里让我重画这一张。'));

                continue;
            }
            $fields = $drawn ? count(array_filter($drawing->form($key, $this->missing($drawing, $history, $key, $done), [], $notes)['fields'], static fn (array $f): bool => $f['parent'] === null)) : null;
            $forms[] = ['key' => $key, 'name' => $state->name, 'node_type' => $drawing->nodeType($key), 'fields' => $fields];
        }

        $plan = $this->plan($drawing, $history, $rules, $system, $done, $notes, true);
        $built = [];
        $batches = [];
        $groups = [];
        $todo = [];
        foreach ($plan['batches'] as $batch) {
            $todo[$batch['kind'] === 'form' ? $batch['target']['key'] : ''] = true;
            $batches[] = ['pace' => $batch['pace'], 'steps' => $batch['steps']];
            if ($batch['kind'] === 'approval') {
                $built[$batch['target']['form']] = $batch['info'];
            } elseif ($batch['kind'] === 'structure') {
                $groups[] = $batch['target']['name'];
            }
        }
        // 上次搭好、这次没有要补的不再列；没搭成的会重新出现
        $ready = count($forms);
        $forms = array_values(array_filter($forms, static fn (array $f): bool => isset($todo[$f['key']]) || ! $history->forms[$f['key']]->saved));
        if (($ready -= count($forms)) > 0) {
            $notes->add("有 {$ready} 张表单上次已经搭好，这次不重复建。");
        }
        $listed = array_column($forms, 'key');
        foreach ($drawing->formKeys() as $key) {
            $state = $history->forms[$key];
            // 表单上次搭好、审批流还没搭的，也要列
            if ($drawing->nodeType($key) !== 'flow_form' || $adopted[$key] || $state->gone || (! in_array($key, $listed, true) && ! $state->saved) || ($state->flowPlanned && ! isset($built[$key]))) {
                continue;
            }
            if ($drawing->flow($key) === null && $done) {
                $notes->add('表单'.Text::short($state->name).'的审批流图纸没画成，请在设计器里手工配置审批人。');
            }
            $flows[] = ['form' => $key, 'name' => $state->name, 'nodes' => $built[$key]['nodes'] ?? null, 'note' => $built[$key]['note'] ?? '画完图纸再定'];
        }
        for ($i = 0; $i < $toDraw; $i++) {
            $n = $history->formBatches + $i;
            $batches[] = ['pace' => self::pace($n), 'steps' => Estimator::typical()];
        }

        foreach ($drawing->groups() as $g) {
            if ($g['nested']) {
                $notes->add('分组'.Text::short($g['name']).'原来在别的分组里面，鼠标只能建最外一层，搭完可以自己拖进去。');
            }
        }
        if (($pages = $drawing->skippedPages()) > 0) {
            $notes->add("另有 {$pages} 个仪表盘或页面，这一版鼠标还搭不了，没有算在里面。");
        }
        $rules->problems($blueprint, $done, $notes);

        $points = Estimator::points($toDraw, max(1, count($drawing->formKeys())), max(0.0, (float) config('ai_generation.estimate.points_per_form', 6)));
        $balance = $this->balance((int) $session->company_id);
        // 画好的不再花点数；没画的按每张最多要花的算，宁可少说一张
        $afford = $balance === null || $toDraw === 0 ? count($forms) : min(count($forms), count($forms) - $toDraw + (int) floor(max(0, $balance) * $toDraw / max(1, $points['max'])));

        return [
            'groups' => $groups, 'forms' => $forms, 'flows' => $flows,
            'points' => $points + ['balance' => $balance, 'enough' => $balance === null || $balance >= $points['max'], 'affordable_forms' => $afford],
            'seconds' => Estimator::seconds($batches), 'notes' => $notes->all(),
        ];
    }

    public function nextBatches(CubeRun $run, array $snapshot, array $existing): PlanChunk
    {
        $session = AiGenSession::query()->findOrFail($run->session_id);
        $drawing = new Drawing($this->blueprints->latest($session));
        $history = History::load($drawing, $snapshot, $run->session_id, $run->system_app_id, $run);
        $done = $this->pipeline->isPipelineDone($session);
        $cap = is_int($run->checklist_json['max_forms'] ?? null) ? max(1, $run->checklist_json['max_forms']) : null;
        $plan = $this->plan($drawing, $history, new RuleBasis($this->rules->effective($run->company_id)), $run->system_app_id, $done, new Notes, false, $cap);

        $batches = array_map(static fn (array $b): array => array_diff_key($b, ['info' => 1]), array_slice($plan['batches'], 0, self::CHUNK));
        $enough = $done || ($cap !== null && $this->counted($drawing, $history, false) >= $cap);
        $complete = $enough && ! $plan['waiting'] && count($plan['batches']) <= self::CHUNK;

        return new PlanChunk($batches, $complete, $this->waitText($session, $drawing, $history, $done));
    }

    public function replan(CubeRun $run, CubeBatch $batch, string $reason, ?array $current, array $snapshot): ReplanResult
    {
        $steps = History::plain(CubeStep::query()->where('batch_id', $batch->id)->where('status', '!=', 'void')->orderBy('seq')->orderBy('id')->get());
        $landed = static fn (string $action): bool => array_filter($steps, static fn (array $s): bool => $s['action'] === $action && in_array($s['status'], ['done', 'skipped'], true)) !== [];

        if ($batch->kind === 'structure' || $landed('form.save') || $landed('approval.save_draft')) {
            return ReplanResult::keep();
        }

        $session = AiGenSession::query()->findOrFail($run->session_id);
        $drawing = new Drawing($this->blueprints->latest($session));
        $history = History::load($drawing, $snapshot, $run->session_id, $run->system_app_id, $run, $batch->seq);
        $rules = new RuleBasis($this->rules->effective($run->company_id));
        $done = $this->pipeline->isPipelineDone($session);

        if ($batch->kind === 'approval') {
            if ($reason === 'takeover') {
                return ReplanResult::keep();
            }
            if ($reason === 'conflict' || array_filter($steps, static fn (array $s): bool => in_array($s['status'], ['taken_over', 'undone'], true)) !== []) {
                // 从头再搭会把人改过的审批人、条件盖掉，所以停下来，不替他决定
                return ReplanResult::ask(Text::short((string) $batch->title).'有人动过，我从头再搭会盖掉改好的。请先保存草稿，剩下的在设计器里接着设；这一项我先放着，可以吗？');
            }
            $plan = $this->approval($drawing, $history, (string) $batch->target_json['form'], $rules, $run->system_app_id, new Notes);

            return $plan === null ? ReplanResult::ask('这张表单的审批流图纸不见了，要先放着吗？') : ReplanResult::batch(array_diff_key($plan, ['info' => 1]), ['从头再搭一遍审批流，没保存的不算']);
        }

        $key = (string) $batch->target_json['key'];
        $state = $history->forms[$key] ?? null;
        if ($state === null || ! $drawing->drawn($key)) {
            return $reason === 'takeover' ? ReplanResult::keep() : ReplanResult::ask('图纸里已经没有这张表单了，要先放着吗？');
        }
        $known = $current !== null && is_array($current['fields'] ?? null);
        if (! $known && $reason !== 'failed') {
            return $reason === 'takeover' ? ReplanResult::keep() : ReplanResult::ask('表单'.Text::short($state->name).'被别人改过了。要以现在的样子为准接着搭，还是先放着？');
        }

        $object = History::load($drawing, $snapshot, $run->session_id, $run->system_app_id, $run)->forms[$key];
        $column = $object->columnId ?? (is_int($batch->target_json['column_id'] ?? null) ? $batch->target_json['column_id'] : null);
        if ($column === null && $reason === 'takeover') {
            // 栏目都还没建出来，没有什么可合并的
            return ReplanResult::keep();
        }

        // 失败一次先重试，再失败就不做那一项，免得整张表单卡住
        $giveUp = $batch->failures >= 2;
        $played = array_values(array_filter($steps, static fn (array $s): bool => ! in_array($s['status'], ['pending', 'issued'], true) && ($giveUp || $s['status'] !== 'failed')));
        $before = $state->canvas;
        $now = Canvas::replay($played, $before);
        $refs = array_filter($batch->refs_json ?? [], 'is_string') + array_filter(array_map(static fn (array $f): mixed => $f['id'] ?? null, $now->fields), 'is_string');
        foreach ($batch->fields_json ?? [] as $code => $f) {
            if (is_string($f['id'] ?? null) && $f['id'] !== '') {
                $refs[$code] ??= $f['id'];
            }
        }
        // 上一次重排时人已经定下的，这次接着算数
        $now->load($batch->fields_json ?? [], true);

        $restart = $reason !== 'takeover';
        $changes = [];
        $wanted = $drawing->form($key, $this->missing($drawing, $history, $key, $done), $this->later($drawing, $history, $key, $done));
        // 上一次重做时定下的先后：做到一半又重来，也照它
        $wanted['fields'] = self::inHumanOrder($wanted['fields'], array_filter(array_map(static fn (array $f): mixed => $f['at'] ?? null, $batch->fields_json ?? []), 'is_int'));
        $merged = $now;
        if ($known) {
            // 冲突时引擎会先重新打开再报画布，没保存的字段本来就不在上面，不能当成人删掉的
            $unsaved = array_intersect_key($refs, array_diff_key($now->fields, $before->fields));
            $reopened = $reason === 'conflict' && array_intersect($unsaved, array_column($current['fields'], 'id')) === [];
            $base = $now;
            if ($reopened) {
                $base = clone $before;
                [$base->locked, $base->gone, $base->name] = [$now->locked, $now->gone, $now->name];
            }
            $merge = new CanvasMerge;
            $merged = $merge->merge($base, $current, $refs, $wanted['fields']);
            $changes = $merge->changes;
        }
        $now = $restart ? $this->fromSaved($before, $now, $merged, $wanted) : $merged;
        foreach ($wanted['fields'] as $i => $field) {
            // 人定的值还没补回画布的，接着照人的补
            $wanted['fields'][$i] = array_replace($field, array_intersect_key($now->redo[$field['code']] ?? [], $field));
        }
        if ($giveUp) {
            foreach ($steps as $s) {
                if ($s['status'] === 'failed' && isset($s['params']['field'])) {
                    $title = $now->fields[$s['params']['field']]['label'] ?? (array_column($wanted['fields'], 'label', 'code')[$s['params']['field']] ?? '一个字段');
                    $changes[] = Text::short($title).'有一项设置一直没设上，先跳过，请搭完后手工补';
                }
            }
        }

        $plan = $this->formBatch($drawing, $history, $key, $now, $wanted, $rules, $restart ? ($column === null ? 'new' : 'open') : 'go on', $column, $dropped);
        $plan['ref'] = (string) $batch->ref;
        $plan['pace'] = (string) $batch->pace;
        $plan['title'] = (string) $batch->title;

        return ReplanResult::batch($plan, array_values(array_unique([...$changes, ...$dropped])));
    }

    // ---------- 排顺序 ----------

    /**
     * 现在能排的批。排一批就记进 $history，后面的接着按它算。
     *
     * @param  bool  $dry  只为估时间：补存还等不到真实编号，用典型步骤代替
     * @return array{batches: list<array<string, mixed>>, waiting: bool}
     */
    private function plan(Drawing $drawing, History $history, RuleBasis $rules, int $system, bool $done, Notes $notes, bool $dry = false, ?int $cap = null): array
    {
        $batches = [];
        // 够数的图纸都画好了：不再等后面的图纸，关联到没画的表单的字段留到下次补
        $settled = $done || ($cap !== null && $this->counted($drawing, $history, true) >= $cap);

        foreach ($drawing->groups() as $key => $group) {
            if (isset($history->groups[$key]) || $history->humanGroup($group['name']) !== null) {
                continue;
            }
            $ref = 'structure:'.$key;
            $history->groups[$key] = ['ref' => $ref, 'ready' => false, 'gone' => false];
            $batches[] = [
                'ref' => $ref, 'kind' => 'structure', 'title' => $group['name'], 'pace' => 'slow', 'depends_on' => [],
                'target' => ['kind' => 'group', 'key' => $key, 'name' => $group['name']], 'fields' => [],
                'steps' => [['action' => 'tree.addGroup', 'params' => ['name' => $group['name']], 'say' => '新建分组'.Text::short($group['name']), 'why' => '先分好类，表单好找']],
            ];
        }

        $waiting = false;
        $held = [];
        foreach ($this->order($drawing, $history, $settled) as $key) {
            if ($cap !== null && $this->counted($drawing, $history, false) + count($held) >= $cap) {
                break;
            }
            if (! $dry && ($this->busyTargets($drawing, $history, $key) || array_intersect($drawing->targets($key), $held) !== [])) {
                // 来源表单存好以后再排：人可能正在改它的字段名，提前写死就对不上了
                $waiting = true;
                $held[] = $key;

                continue;
            }
            $missing = $this->missing($drawing, $history, $key, $done);
            $later = $this->later($drawing, $history, $key, $done);
            $wanted = $drawing->form($key, $missing, $later);
            if ($wanted['fields'] === []) {
                // 整张只有要等别人的关联：空表单存不了，关联先用文字框
                $wanted = $drawing->form($key, [...$missing, ...$later]);
            }
            $batches[] = $this->formBatch($drawing, $history, $key, new Canvas, $wanted, $rules, 'new', null);
        }

        foreach ($settled ? $drawing->formKeys() : [] as $key) {
            $state = $history->forms[$key];
            if ($state->human || $state->gone || ! $drawing->drawn($key) || ! ($state->saved || $state->status !== null) || $state->count > self::MAX_RESAVES) {
                continue;
            }
            $missing = $this->missing($drawing, $history, $key, $done);
            // 这次不搭的表单，关联先空着
            $absent = array_values(array_filter($drawing->targets($key), static fn (string $t): bool => $t !== $key && ! in_array($t, $missing, true) && ! $history->forms[$t]->available()));
            $wanted = $drawing->form($key, $missing, $absent);
            $canvas = clone $state->canvas;
            $more = $this->steps($drawing, $history, $key, $canvas, $wanted, $rules);
            if ($more === []) {
                continue;
            }
            if ($state->busy()) {
                // 等这张保存好、拿到真实编号，再按那时的样子补
                $waiting = true;
                if ($dry) {
                    $batches[] = ['kind' => 'form', 'pace' => 'normal', 'steps' => [['action' => 'tree.openForm'], ...$more, ['action' => 'form.save']], 'target' => ['key' => $key]];
                    $notes->add('表单'.Text::short($state->name).(count($more) > 20 ? '内容特别多，会分两次做、多保存一次。' : '要等关联的表单建好以后再补一次关联，会多保存一次。'));
                    $state->canvas = $canvas;
                }

                continue;
            }
            if (! $dry && $this->busyTargets($drawing, $history, $key)) {
                $waiting = true;

                continue;
            }
            $ready = $state->saved && ! in_array($state->status, ['parked', 'blocked'], true) && $state->columnId !== null
                && array_filter($state->canvas->fields, static fn (array $f): bool => empty($f['id'])) === [];
            if ($ready) {
                $batches[] = $this->formBatch($drawing, $history, $key, clone $state->canvas, $wanted, $rules, 'open', $state->columnId);
            }
        }

        foreach ($drawing->formKeys() as $key) {
            $state = $history->forms[$key];
            $flow = $drawing->flow($key);
            if ($flow === null || $drawing->nodeType($key) !== 'flow_form' || $state->human || $state->gone || $state->flowPlanned || ! ($state->saved || $state->status !== null)) {
                continue;
            }
            if (! $dry && $state->busy()) {
                // 表单存好再排审批流：条件和审批人用到的字段，以人最后留下的为准
                $waiting = true;

                continue;
            }
            $batch = $this->approval($drawing, $history, $key, $rules, $system, $notes);
            $state->flowPlanned = true;
            if ($batch !== null) {
                $history->flowBatches++;
                $batches[] = $batch;
            }
        }

        return ['batches' => $batches, 'waiting' => $waiting];
    }

    /** 这次搭建算进张数的表单：已经排了的；$ready 时连画好了还没排的也算 */
    private function counted(Drawing $drawing, History $history, bool $ready): int
    {
        return count(array_filter($drawing->formKeys(), static function (string $key) use ($drawing, $history, $ready): bool {
            $state = $history->forms[$key];

            return $state->count > 0 || ($ready && $drawing->drawn($key) && ! $state->available() && ! $state->gone);
        }));
    }

    /**
     * 还没排的、画好了的表单，按「被引用的在前」排好。要等别的图纸的先不给；
     * 互相引用的挑被用得最多的先建，缺的关联以后补。
     *
     * @return \Generator<string>
     */
    private function order(Drawing $drawing, History $history, bool $done): \Generator
    {
        $left = [];
        foreach ($drawing->formKeys() as $key) {
            $state = $history->forms[$key];
            if ($drawing->drawn($key) && ! $state->available() && ! $state->gone) {
                $left[$key] = true;
            }
        }
        $used = [];
        foreach ($drawing->formKeys() as $key) {
            foreach ($drawing->targets($key) as $target) {
                $used[$target] = ($used[$target] ?? 0) + ($target === $key ? 0 : 1);
            }
        }
        $rank = array_flip($drawing->formKeys());
        $first = static function (array $keys) use ($used, $rank): string {
            usort($keys, static fn (string $a, string $b): int => [-($used[$a] ?? 0), $rank[$a]] <=> [-($used[$b] ?? 0), $rank[$b]]);

            return $keys[0];
        };

        while ($left !== []) {
            $blocked = fn (string $key): array => array_filter($drawing->targets($key), fn (string $t): bool => $t !== $key && ! $history->forms[$t]->available() && ! $history->forms[$t]->gone && (isset($left[$t]) || (! $done && ! $drawing->drawn($t))));
            // 等图纸的，以及等着它们的，这一轮都不排
            $held = [];
            do {
                $before = count($held);
                foreach (array_keys($left) as $key) {
                    $key = (string) $key;
                    if (array_filter($blocked($key), static fn (string $t): bool => ! isset($left[$t]) || isset($held[$t])) !== []) {
                        $held[$key] = true;
                    }
                }
            } while (count($held) > $before);

            $open = array_map('strval', array_keys(array_diff_key($left, $held)));
            if ($open === []) {
                return;
            }
            $ready = array_values(array_filter($open, static fn (string $k): bool => $blocked($k) === []));
            $next = $first($ready !== [] ? $ready : $open);
            unset($left[$next]);

            yield $next;
        }
    }

    /** @return list<string> 这张表单要引用、但搭不出来的表单 */
    private function missing(Drawing $drawing, History $history, string $key, bool $done): array
    {
        return array_values(array_filter($drawing->targets($key), static function (string $t) use ($drawing, $history, $done): bool {
            $state = $history->forms[$t];

            return $state->gone || ($state->human && $state->canvas->sourceTitles() === []) || ($done && ! $state->available() && ! $drawing->drawn($t));
        }));
    }

    /** 它要引用的表单，有没有正在搭、还没存好的 */
    private function busyTargets(Drawing $drawing, History $history, string $key): bool
    {
        return array_filter($drawing->targets($key), static fn (string $t): bool => $t !== $key && $history->forms[$t]->busy()) !== [];
    }

    /** @return list<string> 以后才有的表单，这次先不放关联 */
    private function later(Drawing $drawing, History $history, string $key, bool $done): array
    {
        $missing = $this->missing($drawing, $history, $key, $done);

        return array_values(array_filter($drawing->targets($key), static fn (string $t): bool => ! in_array($t, $missing, true) && ($t === $key ? ! $history->forms[$t]->saved : ! $history->forms[$t]->available())));
    }

    // ---------- 一批 ----------

    /**
     * @param  string  $start  new 新建 / open 打开已有的 / go on 接着做（画布开着）
     * @param  list<string>|null  $dropped
     * @return array<string, mixed>
     */
    private function formBatch(Drawing $drawing, History $history, string $key, Canvas $canvas, array $wanted, RuleBasis $rules, string $start, ?int $column, ?array &$dropped = null): array
    {
        $state = $history->forms[$key];
        $group = $wanted['group'];
        $name = $canvas->name ?? $wanted['name'];
        $depends = [];
        $adopt = [];
        $steps = [];

        if ($group !== null && ! isset($history->groups[$group]) && ($human = $history->humanGroup($drawing->groups()[$group]['name'] ?? '')) !== null) {
            $adopt[] = ['kind' => 'group', 'key' => $group] + $human;
            $inGroup = true;
        } else {
            $inGroup = $history->groupUsable($group);
        }
        if ($start === 'new') {
            $flow = $wanted['node_type'] === 'flow_form';
            $steps[] = ['action' => 'tree.newForm', 'params' => ['flow' => $flow] + ($inGroup ? ['group' => $group] : []), 'say' => '新建一张'.($flow ? '流程表单' : '普通表单'), 'why' => $flow ? '这张单据要走审批' : '这张表只登记，不用审批'];
            if ($inGroup && ($history->groups[$group]['ref'] ?? null) !== null) {
                $depends[] = $history->groups[$group]['ref'];
            }
        } elseif ($start === 'open') {
            $steps[] = ['action' => 'tree.openForm', 'params' => ['column_id' => $column], 'say' => '打开'.Text::short($state->name), 'why' => '在现在的样子上接着做，不动您改过的'];
        }
        if ($canvas->name === null && ! $state->saved) {
            $steps[] = array_filter(['action' => 'form.rename', 'params' => ['name' => $name], 'say' => '把表单名改成'.Text::short($name), 'rule' => $rules->forName($name)]);
        }

        $before = clone $canvas;
        $work = $this->steps($drawing, $history, $key, $canvas, $wanted, $rules, $dropped);
        if (count($work) > self::MAX_STEPS) {
            $work = array_slice($work, 0, self::MAX_STEPS);
            $canvas = Canvas::replay($work, $before);
        }
        array_push($steps, ...$work);
        $steps[] = ['action' => 'form.save', 'params' => [], 'say' => '保存表单', 'why' => '发布由您来点'];

        foreach ($steps as $step) {
            if ($step['action'] !== 'field.setSource' || ($target = $history->forms[$step['params']['form']]) === $state) {
                continue;
            }
            if ($target->human) {
                $adopt[$step['params']['form']] = ['kind' => 'form', 'key' => $step['params']['form'], 'column_id' => $target->columnId, 'name' => $target->name];
            } elseif ($target->ref !== null) {
                $depends[] = $target->ref;
            }
        }
        if ($state->ref !== null && $start === 'open') {
            $depends[] = $state->ref;
        }

        $n = $state->count + 1;
        $batch = [
            'ref' => 'form:'.$key.($n > 1 ? '#'.$n : ''), 'kind' => 'form', 'title' => $name, 'pace' => self::pace($history->formBatches),
            'depends_on' => array_values(array_unique($depends)),
            'target' => ['kind' => 'form', 'key' => $key, 'name' => $name, 'node_type' => $wanted['node_type']] + ($column !== null ? ['column_id' => $column] : []),
            'fields' => $canvas->map(), 'steps' => $steps,
        ] + ($adopt !== [] ? ['adopt' => array_values($adopt)] : []);

        $canvas->name = $name;
        $state->canvas = $canvas;
        $state->name = $name;
        $state->status = 'pending';
        $state->ref = $batch['ref'];
        $state->count = $n;
        $history->formBatches++;

        return $batch;
    }

    /** @param list<string>|null $dropped  @return list<array<string, mixed>> */
    private function steps(Drawing $drawing, History $history, string $key, Canvas $canvas, array $wanted, RuleBasis $rules, ?array &$dropped = null): array
    {
        $builder = new FormSteps(
            $rules,
            static fn (string $form): array => $form === $key ? $canvas->sourceTitles() : $history->forms[$form]->canvas->sourceTitles(),
            static fn (string $form): string => $history->forms[$form]->name,
        );
        $flow = $drawing->flow($key);
        $steps = $builder->fields($wanted, $canvas, $flow === null ? [] : ApprovalSteps::conditionFields($flow, $drawing->codes($key)));
        $dropped = $builder->dropped;

        return $steps;
    }

    /** @return array<string, mixed>|null */
    private function approval(Drawing $drawing, History $history, string $key, RuleBasis $rules, int $system, Notes $notes): ?array
    {
        $state = $history->forms[$key];
        $flow = $drawing->flow($key);
        $plan = $flow === null ? null : (new ApprovalSteps)->build($system, $key, $state->name, $flow, $state->canvas->fields, $drawing->codes($key), $rules, $notes);
        if ($plan === null) {
            return null;
        }

        return [
            'ref' => 'approval:flow_'.$key, 'kind' => 'approval', 'title' => Text::cut($state->name, 100).'的审批流', 'pace' => $history->flowBatches === 0 ? 'slow' : 'normal',
            'depends_on' => $state->ref !== null ? [$state->ref] : [],
            'target' => ['kind' => 'flow', 'key' => 'flow_'.$key, 'name' => Text::cut($state->name, 100), 'form' => $key],
            'fields' => [], 'steps' => $plan['steps'], 'info' => ['nodes' => $plan['nodes'], 'note' => $plan['note']],
        ];
    }

    // ---------- 重排用 ----------

    /**
     * 重新打开以后，没保存的改动都不在了：从上次保存的样子重做，人改过的值记进 redo，由 AI 照人的意思补回去。
     *
     * @param  array<string, mixed>  $wanted
     */
    private function fromSaved(Canvas $saved, Canvas $now, Canvas $merged, array &$wanted): Canvas
    {
        $from = clone $saved;
        $from->gone = $merged->gone;
        $from->human = $merged->human + $saved->human;
        $from->name = $merged->name;
        $from->redo = $merged->redo;

        foreach ($wanted['fields'] as $field) {
            $code = $field['code'];
            $source = isset($merged->fields[$code]) ? $merged : $now;
            foreach (array_keys(isset($source->fields[$code]) ? ($source->locked[$code] ?? []) : []) as $attribute) {
                if (in_array($attribute, ['source', 'fill'], true) || ! array_key_exists($attribute, $field)) {
                    // 来源和带出规则不替人猜，存过的留着现在的样子；没存过的按图纸，不然会留下一个没有来源的空字段
                    if (isset($saved->fields[$code])) {
                        $from->lock($code, $attribute);
                    }
                } else {
                    unset($from->locked[$code][$attribute]);
                    $from->redo[$code][$attribute] = $source->fields[$code][$attribute];
                }
            }
        }
        $wanted['fields'] = self::inHumanOrder($wanted['fields'], array_flip(array_map('strval', array_keys($merged->fields))));

        return $from;
    }

    /**
     * 人换过顺序的，重做时按人排的放：同一层里谁先谁后照画布，子表的列跟着子表走。
     *
     * @param  list<array<string, mixed>>  $fields  @param array<string, int> $rank  代号 => 第几个  @return list<array<string, mixed>>
     */
    private static function inHumanOrder(array $fields, array $rank): array
    {
        $byParent = [];
        foreach ($fields as $f) {
            $byParent[$f['parent'] ?? ''][] = $f;
        }
        $out = [];
        $place = function (string $parent) use (&$place, &$out, $byParent, $rank): void {
            $level = $byParent[$parent] ?? [];
            // 画布上有的按画布的先后，坐回它们原来占的那几个位置；还没放上去的不动
            $placed = array_values(array_filter($level, static fn (array $f): bool => isset($rank[$f['code']])));
            usort($placed, static fn (array $a, array $b): int => $rank[$a['code']] <=> $rank[$b['code']]);
            foreach ($level as $f) {
                $f = isset($rank[$f['code']]) ? array_shift($placed) : $f;
                $out[] = $f;
                $place((string) $f['code']);
            }
        };
        $place('');

        return $out;
    }

    // ---------- 小工具 ----------

    /** 第一张慢放给人看清楚，第二三张标准，后面快放 */
    private static function pace(int $before): string
    {
        return $before === 0 ? 'slow' : ($before < 3 ? 'normal' : 'fast');
    }

    private function waitText(AiGenSession $session, Drawing $drawing, History $history, bool $done): string
    {
        if ($done) {
            return '等前面的表单存好，接着排下一张';
        }
        if (PipelineProgress::stoppedByUser($session)) {
            return '图纸画到一半停了，点「接着生成」我就继续';
        }
        foreach ($drawing->formKeys() as $key) {
            if (! $drawing->drawn($key) && ! $history->forms[$key]->human) {
                return '正在画'.Text::short($drawing->formName($key)).'的图纸';
            }
        }

        return $drawing->formKeys() === [] ? '正在整理要建哪些表单' : '表单都画好了，正在画审批流';
    }

    /** 剩多少点；问不到或不限额返回 null，不拦人 */
    private function balance(int $companyId): ?float
    {
        try {
            $summary = $this->quota->summary($companyId);
        } catch (Throwable $e) {
            Log::warning('ai.cube.quota_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }

        return ($summary['enforced'] ?? false) && ($summary['remaining'] ?? -1) >= 0 ? (float) $summary['remaining'] : null;
    }
}
