<?php

namespace App\Domain\Generation\Modify\Ops;

use App\Domain\Generation\Artifacts\Dashboard\ReportViewApplier;
use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\ReportDraft;
use App\Domain\Generation\Artifacts\ReportSpec;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\FieldLocator;
use App\Domain\Generation\Modify\PatchRejectedException;

/**
 * 统计报表的口语修改（W2 · 报表与数据聪明化）：set_report。
 *
 * 以前对话里只有 regenerate_data_flow（照版式原样重建）和两条排名版式，「隐患统计按等级和部门都看得到」
 * 「事故统计把等级和损失一起算进去」「证书到期预警按作业类别分开看」「培训统计按部门和类型分开看」
 * 都落不成操作，方案卡上只能写「这条同意后也不会生效」。现在：
 *  - 改已有的报表：在原版式上加分组维度、度量、筛选、时间粒度、预警天数，行业口径（闭环率、超期率）原样留着；
 *  - 到期预警要「按类别分开看」：预警清单不动，另加一张按类别汇总的统计（到期数、已过期数），清单不会丢；
 *  - 新建一张：任何表单都能按要求搭（分组、度量、筛选、到期预警）；
 *  - 表单上没有要分组的那一项（培训记录上的部门只在参培人员明细里）：部门类的先在表单上加一项（选填），照实说老记录是空的。
 * 模型只要给 flowCode（或 formKey）和 say（用户原话）就行，维度、度量由 ReportIntent 从话里认；也可以显式给 dimensions / measures / filters。
 */
final class ReportOps
{
    public const OPS = ['set_report'];

    public const SPEC = <<<'SPEC'
    // ---- 统计报表（W2）：加分组、加度量、筛选、时间粒度、到期预警、前 N 名，改已有的或新建一张 ----
    // 「按等级和部门都看得到」「把等级和损失一起算进去」「按作业类别分开看」「按月 / 按季度」「只看重大隐患」「前 10 名」「30 天内到期」
    // 都用 set_report：改已有的给 flowCode（见「系统里已有的统计报表」），新建给 formKey；say 照抄用户这句话，系统会从话里认出分组和度量。
    // 认不准时显式给：dimensions（字段 code，日期加 grain: day/week/month/quarter/year）、measures（func: count/sum/avg/max/min/count_distinct/count_if/ratio，
    // count_if / ratio 带 values；两个日期的天数用 between: [起, 止]）、filters（op: = != > >= < <= in not_in contains empty not_empty within_days）、
    // window（预警天数）、view（看板 sort: desc/asc、limit: 前 N 名）。不要为了报表去建手填表，也不要编字段。
    { "op": "set_report", "flowCode": "hazard_level_monthly", "say": "隐患统计按等级和部门都看得到" },
    { "op": "set_report", "formKey": "frm_x", "name": "隐患按部门统计", "say": "按部门看隐患数和整改投入合计，前10名",
      "dimensions": [ { "field": "owner_dept" } ], "measures": [ { "func": "count" }, { "func": "sum", "field": "rectify_cost" } ], "view": { "sort": "desc", "limit": 10 } },
SPEC;

    public static function apply(BlueprintPatcher $p, Blueprint $blueprint, string $name, array $op): Blueprint
    {
        $outcome = self::run($blueprint, $op, $p->opsDataFlows());

        // 要按部门分、表单上却没有部门这一项：先加一项（选填），再搭报表
        if (($outcome['missing'] ?? null) !== null) {
            $missing = $outcome['missing'];
            $fields = $blueprint->fields($missing['formKey']);
            [$all, $added] = $p->opsAddFields($fields, [$missing['field']]);
            $blueprint = $p->opsPutFields($blueprint, $missing['formKey'], $all);
            $code = (string) ($added[0]['code'] ?? '');
            $p->opsNote('warning', 'modify.report_field_added', '「'.$missing['formName'].'」上原来没有「'.$missing['word'].'」这一项'.$missing['why'].'，已加一项「'.$missing['field']['label'].'」（选填），以后填了才能按它统计；以前的记录这一项是空的。');
            $op['dimensions'] = array_merge(is_array($op['dimensions'] ?? null) ? $op['dimensions'] : [], [['field' => $code]]);
            $op['__added'] = array_merge((array) ($op['__added'] ?? []), [$missing['word']]);
            $outcome = self::run($blueprint, $op, $p->opsDataFlows());

            if (($outcome['missing'] ?? null) !== null) {
                throw PatchRejectedException::of('报表要的「'.$outcome['missing']['word'].'」在表单上找不到。');
            }
        }

        foreach ($outcome['notes'] as $note) {
            $p->opsNote($note['level'], $note['code'], $note['message']);
        }

        return $outcome['blueprint'];
    }

    /**
     * 不依赖补丁器的那部分（测试、看板直接调）。
     *
     * @return array{blueprint: Blueprint, notes: list<array{level: string, code: string, message: string}>, missing?: array<string, mixed>, flow_code?: string}
     */
    public static function run(Blueprint $blueprint, array $op, DataFlowCatalog $catalog): array
    {
        $say = trim(implode(' ', array_filter([(string) ($op['say'] ?? ''), (string) ($op['because'] ?? '')])));
        $flows = $blueprint->dataFlows();
        [$at, $base, $formKey] = self::target($blueprint, $op, $catalog, $say);

        if ($formKey === '' || ! $blueprint->isFormColumn($formKey)) {
            throw PatchRejectedException::of(
                'set_report 不知道是哪张报表、用哪张表单的数据。',
                '改已有的报表给 flowCode（现有的：'.self::flowList($flows).'）；新建给 formKey（数据来源表单的 key）。',
            );
        }

        $column = $blueprint->findColumn($formKey) ?? [];
        $formName = (string) ($column['name'] ?? $formKey);
        $fields = $blueprint->fields($formKey);
        $top = array_values(array_filter($fields, static fn (array $f): bool => ($f['parentId'] ?? null) === null));

        if ($top === []) {
            throw PatchRejectedException::of('表单「'.$formName.'」还没有填写项，搭不了报表。', '等字段生成完再加报表。');
        }

        $existing = $at === null ? null : $flows[$at];
        $prefer = array_values(array_filter(array_map(static fn ($s): string => (string) ($s['code'] ?? ''), is_array($existing['slots'] ?? null) ? $existing['slots'] : [])));
        $intent = ReportIntent::parse($say, $fields, $prefer);
        $delta = self::delta($op, $intent, $fields);

        // 部门类的维度在主表上找不到（只在明细里，或者根本没有）：交给 apply() 先加一项
        foreach ($intent['unresolved'] as $word) {
            if (preg_match('/部门|科室|车间|班组/u', $word) === 1 && ! in_array($word, (array) ($op['__added'] ?? []), true)
                && array_filter($top, static fn (array $f): bool => in_array((string) ($f['type'] ?? ''), ['department_picker', 'department_multi'], true)) === []) {
                $inSub = array_filter($fields, static fn (array $f): bool => ($f['parentId'] ?? null) !== null && in_array((string) ($f['type'] ?? ''), ['department_picker', 'department_multi'], true)) !== [];
                $stem = (string) preg_replace('/(台账|登记表|登记|记录表|记录|档案|清单|报告|管理)$/u', '', $formName);

                return ['blueprint' => $blueprint, 'notes' => [], 'missing' => [
                    'formKey' => $formKey,
                    'formName' => $formName,
                    'word' => $word,
                    'why' => $inSub ? '（部门只在明细里，明细里的项进不了统计报表）' : '',
                    'field' => ['key' => 'report_dept', 'label' => mb_substr($stem !== '' ? $stem : $formName, 0, 8).'部门', 'type' => 'department_picker', 'required' => false],
                ]];
            }
        }

        $name = trim((string) ($op['name'] ?? ''));
        $view = array_replace($intent['view'], is_array($op['view'] ?? null) ? array_intersect_key($op['view'], array_flip(['sort', 'by', 'limit'])) : []);
        $notes = [];

        // ---- 改已有的（或知识包里还没铺的版式）----
        if ($base !== null) {
            // 槽位先钉到这套系统真实的字段上：已有的用它现在对上的，知识包里还没铺的先试展开一次
            $resolved = is_array($existing['slots'] ?? null) ? $existing['slots'] : [];

            if ($existing === null) {
                $resolved = (new DataFlowBuilder)->build($base, is_array($op['params'] ?? null) ? $op['params'] : [], $fields, $formKey, $formName)['slots'];
            }

            $draft = new ReportDraft(
                is_array($existing['params']['definition'] ?? null) ? $existing['params']['definition'] : $base,
                $fields,
                $resolved,
            );

            // 复测 F8：清单 / 预警上「把首次回复期限、最终回复期限列进去」——日期项、没说按月按季，是要多列几列，不是按它分组
            // 复测 F10（会话 65 #99）：「到期预警里加上保管人和下次到期日期两列」——模型把要加的列放进了 dimensions，
            // 以前非日期项一律走 companion() 另建汇总表，原预警一列没加、筛选也丢了。现在客户没明说「按 X 汇总 / 统计 / 分开看 / 多少」，
            // 清单 / 预警上给的 dimensions 一律当成要多列的项，加到原报表上；只有明说要汇总才另起一张
            if (! $draft->isGrouped() && $delta['dimensions'] !== []) {
                $summary = self::wantsSummary((string) ($op['say'] ?? ''), $name);
                $keep = [];
                foreach ($delta['dimensions'] as $d) {
                    $f = ReportSpec::field($fields, is_array($d) ? ($d['field'] ?? null) : $d);
                    $isDate = $f !== null && in_array((string) ($f['type'] ?? ''), ['date_time', 'date', 'datetime'], true);
                    if ($f !== null && (! $summary || ($isDate && ! (is_array($d) && isset($d['grain'])) && $delta['grain'] === null))) {
                        $delta['show'][] = (string) $f['code'];
                    } else {
                        $keep[] = $d;
                    }
                }
                $delta['dimensions'] = $keep;
            }
            // 复测 F10 自测（会话 65 卡 #100）：模型顺手给了 measures: count——清单 / 预警上没说要汇总时，套上计数就把整张清单
            // 压成一个「计量设备卡数」，加的列全没了。客户没明说要统计 / 汇总 / 合计时，清单上的度量不要
            if (! $draft->isGrouped() && $delta['measures'] !== [] && ! self::wantsSummary((string) ($op['say'] ?? ''), $name)) {
                $delta['measures'] = [];
            }

            // 到期预警要「按类别分开看」：清单保留，另加一张按类别汇总的（筛选条件一起带过去）
            if (! $draft->isGrouped() && $delta['dimensions'] !== []) {
                return self::companion($blueprint, $draft, $existing ?? ['name' => $base['name'] ?? '', 'pattern_code' => (string) ($op['flowCode'] ?? '')], $formKey, $formName, $fields, $delta, $view, $name, $op);
            }

            self::amend($draft, $delta, $fields);
            $flowCode = $existing !== null ? (string) $existing['pattern_code'] : (string) ($base['code'] ?? $op['flowCode'] ?? '');
            $title = $name !== '' ? $name : (string) ($existing['name'] ?? $base['name'] ?? $flowCode);
        } else {
            // ---- 新建一张 ----
            // 复测 F8 · 轻微：「加一张整改单到期预警报表」要的是逐条列出快到期的单子；客户没说按什么汇总 / 统计时，模型给的分组项改成清单里多列的项
            if ($delta['expiry'] !== null && $delta['dimensions'] !== [] && preg_match('/预警|清单|明细|快到期|临期/u', $say.$name) === 1
                && preg_match('/按|汇总|统计|分布|排行|排名|多少|数量|几张|几条|计数/u', (string) ($op['say'] ?? '').$name) !== 1) {
                foreach ($delta['dimensions'] as $d) {
                    $f = ReportSpec::field($fields, is_array($d) ? ($d['field'] ?? null) : $d);
                    if ($f !== null) {
                        $delta['show'][] = (string) $f['code'];
                    }
                }
                $delta['dimensions'] = [];
            }
            $flowCode = ReportSpec::codeFor($formKey, json_encode([$delta['dimensions'], $delta['measures'], $delta['filters'], $delta['expiry']]) ?: $say);
            $title = $name !== '' ? $name : self::autoName($formName, $delta, $fields);
            $draft = ReportDraft::blank($flowCode, $title, $formKey, $formName, $fields);
            self::amend($draft, $delta, $fields);

            if (! $draft->isGrouped() && $delta['expiry'] === null && $delta['show'] === []) {
                $draft->addMeasure(['func' => 'count']);
            }
        }

        if ($draft->done() === [] && $view === [] && ! isset($op['schedule']) && $name === '') {
            throw PatchRejectedException::of(
                '没认出要把报表改成什么样'.($intent['unresolved'] !== [] ? '（「'.implode('」「', $intent['unresolved']).'」在「'.$formName.'」上找不到）' : '').'。',
                '这张表单能拿来统计的项：'.self::fieldNames($top).'。显式给 dimensions / measures（字段 code），或者在 reply 里照实说缺哪一项。',
            );
        }

        $draft->setName($title);

        if (isset($op['schedule'])) {
            $draft->setSchedule((string) $op['schedule']);
        }

        $entry = self::entry($blueprint, $draft, $flowCode, $title, $formKey, $formName, $fields, $view, is_array($existing['params'] ?? null) ? $existing['params'] : []);
        $flows = $blueprint->dataFlows();
        $at = self::indexOf($flows, $flowCode);

        if ($at === null) {
            $flows[] = $entry;
        } else {
            $flows[$at] = $entry;
        }

        $notes[] = ['level' => 'info', 'code' => 'modify.report_set', 'message' => '统计报表「'.$title.'」：'.implode('；', $draft->done() ?: ['设置已更新']).'。'];
        $notes = array_merge($notes, self::refusals($draft, $intent, $formName));

        $patched = $blueprint->with('data_flows', array_values($flows));

        // jdy2-g6：前 N 名 / 排序真正落到看板组件上（以前只存着、回复里说做到了，看板上并没有生效）；回复照实说落到了哪张图
        if ($view !== []) {
            $applied = ReportViewApplier::apply($patched, $patched->dashboards(), $entry);

            if ($applied['applied'] !== []) {
                $patched = $patched->with('dashboards', $applied['dashboards']);
            }

            $notes[] = ['level' => 'info', 'code' => 'modify.report_view', 'message' => ReportViewApplier::describe($title, ReportSpec::viewOf($entry), $applied)];
        }

        return ['blueprint' => $patched, 'notes' => $notes, 'flow_code' => $flowCode];
    }

    // ---------- 内部 ----------

    /**
     * 改哪张：flowCode 指到已有的 → 它；指到知识包里还没铺的版式 → 那个版式；没给 → 按话里的名字找最像的已有报表；都不是 → 新建。
     *
     * @return array{0: ?int, 1: ?array, 2: string} 已有报表的下标、底版版式、数据源表单
     */
    private static function target(Blueprint $blueprint, array $op, DataFlowCatalog $catalog, string $say): array
    {
        $flows = $blueprint->dataFlows();
        $code = trim((string) ($op['flowCode'] ?? $op['patternCode'] ?? ''));
        $formKey = self::formKey($blueprint, (string) ($op['formKey'] ?? ''));

        $at = $code === '' ? null : self::indexOf($flows, $code);

        if ($at === null && $code !== '') {
            // 名字一字不差也认（模型偶尔把报表名当 code 填）
            foreach ($flows as $i => $f) {
                if ((string) ($f['name'] ?? '') === $code) {
                    $at = $i;
                }
            }
        }

        if ($at !== null) {
            $flow = $flows[$at];

            return [$at, self::baseOf($flow, $catalog), (string) ($flow['__columnKey'] ?? '')];
        }

        if ($code !== '' && ! ReportSpec::isCustom($code)) {
            $definition = $catalog->get($code);

            if ($definition !== null && ($definition['custom'] ?? false) !== true && (string) ($definition['source']['form_key'] ?? '') !== '') {
                $source = $formKey !== '' ? $formKey : self::formKey($blueprint, (string) $definition['source']['form_key'], (string) ($definition['source']['form_name'] ?? ''));

                return [null, $definition, $source];
            }
        }

        // 没给 flowCode：话里点到了哪张已有的报表（给了 formKey 的是要新建一张，不去猜，免得把别的报表改了）
        $hint = trim($say.' '.(string) ($op['name'] ?? ''));

        $wantsNew = preg_match('/(加|新建|新增|新做|另加|再加|另做|再做|做)(一|个|一个)?张/u', $hint) === 1;

        if ($hint !== '' && $flows !== [] && $formKey === '' && ! $wantsNew) {
            $scores = [];

            foreach ($flows as $i => $f) {
                if ($formKey !== '' && (string) ($f['__columnKey'] ?? '') !== $formKey) {
                    continue;
                }

                $score = FieldLocator::similarity($hint, (string) ($f['name'] ?? '')) + 0.5 * FieldLocator::similarity($hint, (string) ($f['form_name'] ?? ''));
                $alert = (string) ($f['kind'] ?? '') === 'alert';
                $score += preg_match('/预警|到期|过期(?!率)|提醒/u', $hint) === 1 ? ($alert ? 4 : 0) : ($alert ? -3 : 1);

                foreach (ReportSpec::describe($f)['dimensions'] as $dim) {
                    if (mb_strlen($dim) >= 2 && FieldLocator::similarity($hint, $dim) >= 6) {
                        $score += 2;
                    }
                }

                $scores[$i] = $score;
            }

            arsort($scores);
            $best = array_key_first($scores);

            if ($best !== null && $scores[$best] >= 8) {
                $flow = $flows[$best];

                return [$best, self::baseOf($flow, $catalog), (string) ($flow['__columnKey'] ?? '')];
            }
        }

        if ($formKey === '' && $hint !== '') {
            $formKey = self::guessForm($blueprint, $hint);
        }

        return [null, null, $formKey];
    }

    /**
     * 新建报表没给 formKey：按话找表单。名字像的前几张里，挑话里的分组、度量在它上面认得最全的；
     * 名字的主干（「隐患登记台账」→「隐患」）整个出现在话里、已经是某张报表数据源（台账类）的再加分。
     */
    private static function guessForm(Blueprint $blueprint, string $hint): string
    {
        $scores = array_slice(array_filter(FieldLocator::formScores($blueprint, $hint), static fn (float $s): bool => $s >= 6), 0, 6, true);
        $sources = array_count_values(array_map(static fn (array $f): string => (string) ($f['__columnKey'] ?? ''), $blueprint->dataFlows()));
        $best = '';
        $bestScore = -INF;

        foreach ($scores as $key => $score) {
            $column = $blueprint->findColumn((string) $key) ?? [];
            $intent = ReportIntent::parse($hint, $blueprint->fields((string) $key));
            $fit = 3 * (count($intent['dimensions']) + count($intent['measures']) + count($intent['filters'])) - 4 * count($intent['unresolved']);
            $stem = \App\Domain\Generation\Artifacts\ReportInference::stem((string) ($column['name'] ?? ''));
            $total = $score + $fit + (mb_strpos($hint, $stem) !== false ? 4 : 0) + min(4, 2 * ($sources[(string) $key] ?? 0));

            if ($total > $bestScore) {
                $best = (string) $key;
                $bestScore = $total;
            }
        }

        return $best;
    }

    /** 已有报表的底版：改过的用存下来的版式，否则按目录里的原版式 */
    private static function baseOf(array $flow, DataFlowCatalog $catalog): array
    {
        if (is_array($flow['params']['definition'] ?? null)) {
            return $flow['params']['definition'];
        }

        $definition = $catalog->get((string) ($flow['pattern_code'] ?? ''));

        // 这一轮的目录里没有（会话没挂专家、专家换过）：到随系统发的行业知识包里按 code 找原版式
        if ($definition === null || ($definition['custom'] ?? false) === true) {
            $definition = self::packFlow((string) ($flow['pattern_code'] ?? '')) ?? $definition;
        }

        if ($definition === null || ($definition['custom'] ?? false) === true || ($definition['steps'] ?? []) === []) {
            throw PatchRejectedException::of('报表「'.($flow['name'] ?? '').'」的版式找不到，改不了。', '可以删掉它（remove_data_flow）再用 set_report 新建一张。');
        }

        // 排名版式的列名跟着字段走（{{label:category}}）：先换成真实列名再改
        $definition['name'] = (string) ($flow['name'] ?? $definition['name'] ?? '');
        $labels = [];

        foreach (is_array($flow['slots'] ?? null) ? $flow['slots'] : [] as $slot => $spec) {
            $labels['{{label:'.$slot.'}}'] = ReportDraft::clean((string) ($spec['label'] ?? $slot)) ?: (string) $slot;
        }

        if ($labels !== []) {
            $walk = static function (mixed $v) use (&$walk, $labels): mixed {
                return is_string($v) ? strtr($v, $labels) : (is_array($v) ? array_map($walk, $v) : $v);
            };
            $definition['steps'] = $walk($definition['steps']);
            $definition['output'] = $walk($definition['output'] ?? []);
        }

        return $definition;
    }

    /** 随系统发的行业知识包（resources/experts/*.json）里按 code 找数据流版式；只读 */
    private static function packFlow(string $code): ?array
    {
        static $index = null;

        if ($code === '') {
            return null;
        }

        if ($index === null) {
            $index = [];

            foreach (glob(resource_path('experts/*.json')) ?: [] as $file) {
                $pack = json_decode((string) file_get_contents($file), true);

                foreach (is_array($pack['data_flows'] ?? null) ? $pack['data_flows'] : [] as $f) {
                    if (is_array($f) && isset($f['code']) && ! isset($index[(string) $f['code']])) {
                        $index[(string) $f['code']] = $f;
                    }
                }
            }
        }

        return $index[$code] ?? null;
    }

    /**
     * 显式给的 + 话里认出来的，合成一份要改的。
     *
     * @return array{dimensions: list<array>, measures: list<array>, filters: list<array>, remove: list<string>, grain: ?string, window: ?int, expiry: ?array, show: list<string>}
     */
    private static function delta(array $op, array $intent, array $fields): array
    {
        $norm = static fn (mixed $list): array => array_values(array_filter(is_array($list) ? $list : [], static fn ($x): bool => is_array($x) || is_string($x)));
        $dims = array_merge($norm($op['dimensions'] ?? null), $intent['dimensions']);
        $measures = array_merge($norm($op['measures'] ?? null), $intent['measures']);
        $filters = array_merge($norm($op['filters'] ?? null), $intent['filters']);

        // 去重：同一个字段只出现一次
        $seen = [];
        $dims = array_values(array_filter($dims, static function ($d) use (&$seen, $fields): bool {
            $f = ReportSpec::field($fields, is_array($d) ? ($d['field'] ?? null) : $d);
            $key = $f === null ? json_encode($d) : (string) $f['code'];

            if (isset($seen[$key])) {
                return false;
            }

            return $seen[$key] = true;
        }));

        $mseen = [];
        $measures = array_values(array_filter($measures, static function ($m) use (&$mseen): bool {
            $key = json_encode([$m['func'] ?? 'count', $m['field'] ?? null, $m['values'] ?? null, $m['between'] ?? null]);

            if (isset($mseen[$key])) {
                return false;
            }

            return $mseen[$key] = true;
        }));

        $expiry = is_array($op['expiry'] ?? null) ? $op['expiry'] : null;

        return [
            'dimensions' => $dims,
            'measures' => $measures,
            'filters' => $filters,
            'remove' => array_values(array_filter(array_merge((array) ($op['removeDimensions'] ?? []), $intent['remove']), 'is_string')),
            'grain' => is_string($op['grain'] ?? null) ? $op['grain'] : $intent['grain'],
            'window' => isset($op['window']) ? (int) $op['window'] : $intent['window'],
            'expiry' => $expiry,
            'show' => array_values(array_filter((array) ($op['show'] ?? []), 'is_string')),
        ];
    }

    private static function amend(ReportDraft $draft, array $delta, array $fields): void
    {
        foreach ($delta['remove'] as $word) {
            $draft->removeDimension($word);
        }

        // 已经按某个日期分组、这次只说了「按季度」：换粒度
        if ($delta['grain'] !== null && $draft->isGrouped()) {
            foreach ($fields as $f) {
                if (in_array((string) ($f['type'] ?? ''), ['date_time', 'date', 'datetime'], true) && $draft->regrain($f, $delta['grain'])) {
                    break;
                }
            }
        }

        if ($delta['window'] !== null && ! $draft->setWindow($delta['window']) && $delta['expiry'] === null && ! $draft->isGrouped()) {
            $due = ReportIntent::match('到期', array_values(array_filter($fields, static fn (array $f): bool => in_array((string) ($f['type'] ?? ''), ['date_time', 'date', 'datetime'], true) && preg_match('/到期|有效期|期限|截止|复审|下次/u', (string) ($f['label'] ?? '')) === 1)));

            if ($due !== null) {
                $delta['expiry'] = ['field' => (string) $due['code'], 'days' => $delta['window']];
            }
        }

        $spec = [
            'expiry' => $delta['expiry'],
            'show' => $delta['show'],
            'filters' => $delta['filters'],
            'dimensions' => array_map(static fn ($d) => is_array($d) ? $d + (isset($d['grain']) || $delta['grain'] === null ? [] : ['grain' => $delta['grain']]) : $d, $delta['dimensions']),
            'measures' => $delta['measures'],
        ];

        ReportSpec::apply($draft, $spec, $fields);
    }

    /**
     * 到期预警 + 按类别分开看：预警清单不动，另加一张「按 X 汇总」的统计：到期数、已过期数。
     */
    private static function companion(Blueprint $blueprint, ReportDraft $alert, array $flow, string $formKey, string $formName, array $fields, array $delta, array $view, string $name, array $op): array
    {
        $dueCode = $alert->expiryField();
        $due = $dueCode === null ? null : ReportSpec::field($fields, $dueCode);

        if ($due === null) {
            // 复测 F8：不是「N 天内到期」那种（「超时未响应」按已过多久筛、或者只是一张明细清单）：照原来的列和筛选另起一张，按类别数条数
            return self::groupedCopy($blueprint, $alert, $flow, $formKey, $formName, $fields, $delta, $view, $name);
        }

        $days = $delta['window'] ?? $alert->window() ?? 60;
        $dimLabels = [];

        foreach ($delta['dimensions'] as $d) {
            $f = ReportSpec::field($fields, is_array($d) ? ($d['field'] ?? null) : $d);

            if ($f !== null) {
                $dimLabels[] = ReportDraft::clean((string) ($f['label'] ?? ''));
            }
        }

        $base = (string) ($flow['name'] ?? '到期预警');
        $title = $name !== '' ? $name : self::companionTitle($base, $dimLabels);
        $code = ReportSpec::codeFor($formKey, 'companion|'.($flow['pattern_code'] ?? '').'|'.implode(',', $dimLabels));
        $draft = ReportDraft::blank($code, $title, $formKey, $formName, $fields);
        $draft->expiry($due, $days);
        $draft->setKind('report');
        // 复测 F10：另起的汇总表要和原预警看同一批单子——原预警上的筛选（「不算停用 / 报废」）和这次新说的筛选都带过去
        $draft->inheritFilters($alert);
        ReportSpec::apply($draft, ['filters' => $delta['filters']], $fields);
        $filterLines = $draft->filterTexts();

        foreach ($delta['dimensions'] as $d) {
            $f = ReportSpec::field($fields, is_array($d) ? ($d['field'] ?? null) : $d);

            if ($f !== null) {
                $draft->addDimension($f, is_array($d) ? ($d['grain'] ?? null) : null);
            }
        }

        $stem = (string) preg_replace('/^(特种作业|相关方|应急)?/u', '', (string) preg_replace('/(到期预警|效期预警|预警|到期)$/u', '', $base));
        $draft->addMeasure(['func' => 'count', 'as' => '到期'.(mb_strlen($stem) >= 2 && mb_strlen($stem) <= 6 ? $stem : '').'数']);
        // 已过期数：剩余天数 < 0 的条数
        $draft->addExpiredCount($due);

        foreach ($delta['measures'] as $m) {
            ReportSpec::apply($draft, ['measures' => [$m]], $fields);
        }

        $entry = self::entry($blueprint, $draft, $code, $title, $formKey, $formName, $fields, $view, []);
        $flows = $blueprint->dataFlows();
        $at = self::indexOf($flows, $code);

        if ($at === null) {
            $flows[] = $entry;
        } else {
            $flows[$at] = $entry;
        }

        return [
            'blueprint' => $blueprint->with('data_flows', array_values($flows)),
            'notes' => [[
                'level' => 'info',
                'code' => 'modify.report_set',
                'message' => '「'.$base.'」原来的到期清单保留不动；另加了统计报表「'.$title.'」：按「'.implode('」×「', $dimLabels).'」分开数 '.$days.' 天内到期的条数，其中已过期的单独算一列'
                    .($filterLines !== [] ? '；和原预警一样只算：'.implode('，', $filterLines) : '').'。',
            ]],
            'flow_code' => $code,
        ];
    }

    /** 清单照原样留着；另加一张同样的筛选、按类别分开数的统计 */
    private static function groupedCopy(Blueprint $blueprint, ReportDraft $list, array $flow, string $formKey, string $formName, array $fields, array $delta, array $view, string $name): array
    {
        $dims = [];
        foreach ($delta['dimensions'] as $d) {
            $f = ReportSpec::field($fields, is_array($d) ? ($d['field'] ?? null) : $d);
            if ($f !== null) {
                $dims[] = [$f, is_array($d) ? ($d['grain'] ?? null) : null];
            }
        }
        if ($dims === []) {
            throw PatchRejectedException::of('「'.($flow['name'] ?? '').'」要按什么分开看，没认出对应的项。', '用 set_report 新建一张：dimensions 给这张单据上真实的分组项。');
        }

        $base = (string) ($flow['name'] ?? '清单');
        $labels = array_map(static fn (array $d): string => ReportDraft::clean((string) ($d[0]['label'] ?? '')), $dims);
        $title = $name !== '' ? $name : self::companionTitle($base, $labels);
        $code = ReportSpec::codeFor($formKey, 'companion|'.($flow['pattern_code'] ?? '').'|'.implode(',', $labels));
        $copy = $list->definition();
        $copy['code'] = $code;
        $copy['name'] = $title;
        $copy['output'] = ['name' => '输出', 'dataset_name' => $title] + (is_array($copy['output'] ?? null) ? $copy['output'] : []);
        $copy['output']['dataset_name'] = $title;
        $draft = new ReportDraft($copy, $fields);
        $draft->setKind('report');
        // 复测 F10：这次新说的筛选也带上（原来的筛选随版式复制过来了）
        ReportSpec::apply($draft, ['filters' => $delta['filters']], $fields);
        foreach ($dims as [$f, $grain]) {
            $draft->addDimension($f, $grain);
        }
        $stem = (string) preg_replace('/(预警|清单|明细|列表)$/u', '', $base);
        $draft->addMeasure(['func' => 'count', 'as' => (mb_strlen($stem) >= 2 && mb_strlen($stem) <= 8 ? $stem : '').'条数']);
        foreach ($delta['measures'] as $m) {
            ReportSpec::apply($draft, ['measures' => [$m]], $fields);
        }

        $entry = self::entry($blueprint, $draft, $code, $title, $formKey, $formName, $fields, $view, []);
        $flows = $blueprint->dataFlows();
        $at = self::indexOf($flows, $code);
        if ($at === null) {
            $flows[] = $entry;
        } else {
            $flows[$at] = $entry;
        }

        return [
            'blueprint' => $blueprint->with('data_flows', array_values($flows)),
            'notes' => [[
                'level' => 'info',
                'code' => 'modify.report_set',
                'message' => '「'.$base.'」原来的清单保留不动；另加了统计报表「'.$title.'」：用同样的筛选条件，按「'.implode('」×「', $labels).'」分开数条数。',
            ]],
            'flow_code' => $code,
        ];
    }

    /**
     * 复测 F10：客户这句话是不是明说了要「汇总 / 统计 / 分开看 / 数多少」。没说的，清单上给的 dimensions 都当多列的项。
     */
    public static function wantsSummary(string $say, string $name = ''): bool
    {
        $text = $say.' '.$name;

        return preg_match('/按.{0,14}?(汇总|统计|分组|分开|分别|分类|归类|看多少|数一?数|排行|排名|对比|分布)|汇总|分组|分开看|分别看|分别统计|各(个|类)?.{0,8}?(多少|几)|有多少|数量|个数|占比|合计|排行|排名|多少(台|个|条|张|件|份|次)|按(月|周|季度?|年)/u', $text) === 1;
    }

    /** 另起的汇总表的名字：维度多了只写前两个（复测 F10：页名被截成「…（按计量编号、名称、使用」） */
    private static function companionTitle(string $base, array $labels): string
    {
        // 看板页名、目录名最多 20 个字：放不下就少写几个维度，再放不下只写「X汇总」
        $labels = array_values(array_filter($labels, static fn (string $l): bool => $l !== ''));
        for ($n = count($labels); $n >= 1; $n--) {
            $title = $base.'（按'.implode('、', array_slice($labels, 0, $n)).($n < count($labels) ? '等' : '').'汇总）';
            if (mb_strlen($title) <= 20) {
                return $title;
            }
        }

        return mb_substr($base, 0, 18).'汇总';
    }

    private static function entry(Blueprint $blueprint, ReportDraft $draft, string $flowCode, string $title, string $formKey, string $formName, array $fields, array $view, array $oldParams): array
    {
        $definition = $draft->definition();
        $params = array_diff_key($oldParams, array_flip(['definition', 'view', 'title']));
        $params['definition'] = $definition;
        $params['title'] = $title;

        if ($view !== []) {
            $params['view'] = array_filter([
                'sort' => in_array($view['sort'] ?? null, ['asc', 'desc'], true) ? $view['sort'] : 'desc',
                'by' => (string) ($view['by'] ?? '') ?: (self::firstMeasure($definition) ?? ''),
                'limit' => isset($view['limit']) ? max(1, min(50, (int) $view['limit'])) : null,
            ], static fn ($v): bool => $v !== null && $v !== '');
        } elseif (isset($oldParams['view'])) {
            $params['view'] = $oldParams['view'];
        }

        $outcome = (new DataFlowBuilder)->build($definition, $params, $fields, $formKey, $formName);

        if ($outcome['data']['nodes'] === [] || ! DataFlowBuilder::validate($outcome['data'], $title)->passed()) {
            $why = implode('；', array_map(static fn (array $n): string => (string) $n['message'], $outcome['notes']));

            throw PatchRejectedException::of('报表「'.$title.'」按这些要求搭不出来'.($why !== '' ? '：'.$why : '').'。', '只用这张表单主表上的字段；求和、平均只能对数字项。');
        }

        return [
            '__columnKey' => $formKey,
            'form_name' => $formName,
            'pattern_code' => $flowCode,
            'name' => mb_substr($title, 0, 128),
            'kind' => (string) ($definition['kind'] ?? 'report'),
            'priority' => (int) ($definition['priority'] ?? 300),
            'schedule' => (string) ($definition['schedule'] ?? 'daily_1'),
            'dataset_name' => mb_substr($title, 0, 128),
            'params' => $params,
            'slots' => $outcome['slots'],
            'data' => $outcome['data'],
        ];
    }

    private static function firstMeasure(array $definition): ?string
    {
        foreach ($definition['steps'] ?? [] as $step) {
            if (($step['type'] ?? '') === 'aggregate') {
                return isset($step['metrics'][0]['as']) ? (string) $step['metrics'][0]['as'] : null;
            }
        }

        return null;
    }

    /** @return list<array{level: string, code: string, message: string}> */
    private static function refusals(ReportDraft $draft, array $intent, string $formName): array
    {
        $out = [];

        foreach ($draft->refused() as $line) {
            $out[] = ['level' => 'warning', 'code' => 'modify.report_refused', 'message' => $line];
        }

        if ($intent['unresolved'] !== []) {
            $out[] = ['level' => 'warning', 'code' => 'modify.report_unresolved', 'message' => '「'.implode('」「', $intent['unresolved']).'」在「'.$formName.'」上找不到对应的填写项，这部分没加。'];
        }

        return $out;
    }

    private static function autoName(string $formName, array $delta, array $fields): string
    {
        $stem = (string) preg_replace('/(台账|登记表|登记|记录表|记录|档案|清单|报告|管理)$/u', '', $formName);
        $labels = [];

        foreach ($delta['dimensions'] as $d) {
            $f = ReportSpec::field($fields, is_array($d) ? ($d['field'] ?? null) : $d);

            if ($f !== null) {
                $labels[] = ReportDraft::clean((string) ($f['label'] ?? ''));
            }
        }

        if ($delta['expiry'] !== null && $labels === []) {
            return mb_substr($stem, 0, 12).'到期预警';
        }

        return mb_substr($stem, 0, 10).($labels !== [] ? '按'.implode('和', array_slice($labels, 0, 2)) : '').'统计';
    }

    private static function formKey(Blueprint $blueprint, string $ref, string $name = ''): string
    {
        $ref = \App\Support\Text::trim($ref, " 「」\"'");

        if ($ref !== '' && $blueprint->isFormColumn($ref)) {
            return $ref;
        }

        foreach ($blueprint->formColumns() as $c) {
            if (($ref !== '' && (string) ($c['name'] ?? '') === $ref) || ($name !== '' && (string) ($c['name'] ?? '') === $name)) {
                return (string) $c['key'];
            }
        }

        return '';
    }

    private static function indexOf(array $flows, string $code): ?int
    {
        foreach ($flows as $i => $f) {
            if ((string) ($f['pattern_code'] ?? '') === $code) {
                return $i;
            }
        }

        return null;
    }

    private static function flowList(array $flows): string
    {
        $out = array_map(static fn (array $f): string => (string) ($f['pattern_code'] ?? '').'「'.($f['name'] ?? '').'」', array_slice($flows, 0, 20));

        return $out === [] ? '（没有）' : implode('、', $out);
    }

    private static function fieldNames(array $top): string
    {
        $names = [];

        foreach ($top as $f) {
            if (! in_array((string) ($f['type'] ?? ''), ReportDraft::NOT_GROUPABLE, true)) {
                $names[] = (string) ($f['label'] ?? '').'('.(string) ($f['code'] ?? '').')';
            }
        }

        return implode('、', array_slice($names, 0, 30));
    }

    /**
     * 提示词里「系统里已有的统计报表」每一张现在算的是什么（改的时候模型知道已经有什么）。
     */
    public static function existingText(Blueprint $blueprint): string
    {
        $lines = [];

        foreach (array_slice($blueprint->dataFlows(), 0, 40) as $flow) {
            $summary = ReportSpec::summary($flow);
            $lines[] = '- '.($flow['pattern_code'] ?? '').'：「'.($flow['name'] ?? '').'」，数据源「'.($flow['form_name'] ?? '').'」'.($summary !== '' ? '；'.$summary : '');
        }

        return implode("\n", $lines);
    }
}
