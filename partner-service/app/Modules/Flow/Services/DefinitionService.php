<?php

namespace App\Modules\Flow\Services;

use App\Modules\Eligibility\Services\RuleEvaluator;
use App\Modules\Flow\Definition\FlowCompiler;
use App\Modules\Flow\Definition\FlowValidator;
use App\Modules\Flow\Definition\FormSchema;
use App\Modules\Flow\Definition\NodeTypes;
use App\Modules\Flow\Support\Audit;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;

/**
 * 流程定义、版本、绑定、申请表单（P2 §3.5）。
 * 草稿可改；发布 = 校验 + 编译 + 冻结（之后只读）；同一编码最多一个草稿；新实例取最新已发布且未「停止新建」的版本。
 */
class DefinitionService
{
    public const TERMINAL = ['approved', 'rejected', 'withdrawn', 'terminated', 'expired', 'discarded'];

    // ---------------- 流程 ----------------

    public function listFlows(): array
    {
        $out = [];
        foreach (DB::table('pf_flows')->orderBy('purpose')->orderBy('flow_code')->get() as $f) {
            $pub = DB::table('pf_flow_versions')->where('flow_code', $f->flow_code)->where('status', 'published')->orderByDesc('version')->first();
            $draft = DB::table('pf_flow_versions')->where('flow_code', $f->flow_code)->where('status', 'draft')->first();
            $out[] = [
                // code / status 给套餐配置页下拉用（J 包）：status = PUBLISHED（有已发布版本）/ DRAFT（只有草稿）
                'code' => $f->flow_code, 'status' => $pub !== null ? 'PUBLISHED' : 'DRAFT',
                'flow_code' => $f->flow_code, 'name' => $f->name, 'purpose' => $f->purpose, 'purpose_name' => NodeTypes::PURPOSES[$f->purpose] ?? $f->purpose,
                'is_system_default' => (bool) $f->is_system_default, 'remark' => $f->remark,
                'latest_published_version' => $pub?->version, 'published_at' => $pub?->published_at,
                'has_draft' => $draft !== null, 'draft_version' => $draft?->version,
                'running_instances' => DB::table('pf_instances')->where('flow_code', $f->flow_code)->whereNotIn('status', self::TERMINAL)->count(),
                'bindings' => DB::table('pf_bindings')->where('flow_code', $f->flow_code)->get(['role_type_code', 'plan_code', 'purpose'])->map(fn ($b) => (array) $b)->all(),
            ];
        }

        return $out;
    }

    public function createFlow(array $in, int $actorId, ?string $ip): array
    {
        $code = strtoupper((string) $in['flow_code']);
        if (! preg_match('/^[A-Z][A-Z0-9_]{1,47}$/', $code)) {
            throw FlowException::invalid(['flow_code' => ['编码只能是大写字母、数字、下划线，字母开头']]);
        }
        if (! isset(NodeTypes::PURPOSES[$in['purpose'] ?? ''])) {
            throw FlowException::invalid(['purpose' => ['用途不对']]);
        }
        if (DB::table('pf_flows')->where('flow_code', $code)->exists()) {
            throw FlowException::duplicate('流程编码已存在');
        }
        DB::transaction(function () use ($code, $in, $actorId): void {
            DB::table('pf_flows')->insert([
                'flow_code' => $code, 'name' => (string) $in['name'], 'purpose' => (string) $in['purpose'],
                'is_system_default' => false, 'remark' => $in['remark'] ?? null, 'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('pf_flow_versions')->insert([
                'flow_code' => $code, 'version' => 1, 'status' => 'draft', 'draft_key' => $code,
                'graph_json' => J::enc(! empty($in['graph']) ? $in['graph'] : self::blankGraph()), 'settings' => J::enc(FlowCompiler::settings((array) ($in['settings'] ?? []))),
                'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);
        });
        Audit::log($actorId, 'flow.create', 'flow', $code, null, $in, $ip);

        return $this->draft($code);
    }

    /**
     * 复制流程的来源：指定版本，或（不指定时）草稿优先、其次最新版本。返回 [graph, settings]。
     *
     * @return array{0: array, 1: array}
     */
    public function sourceDefinition(string $code, ?int $version): array
    {
        $this->flow($code);
        $q = DB::table('pf_flow_versions')->where('flow_code', $code);
        $v = $version !== null
            ? $q->where('version', $version)->first()
            : ((clone $q)->where('status', 'draft')->first() ?? $q->orderByDesc('version')->first());
        if ($v === null) {
            throw FlowException::notFound('要复制的流程版本不存在');
        }

        return [J::dec($v->graph_json), J::dec($v->settings)];
    }

    public static function blankGraph(): array
    {
        return ['nodes' => [
            ['id' => 'start', 'type' => 'start', 'name' => '开始', 'config' => [], 'position' => ['x' => 0, 'y' => 0]],
            ['id' => 'end_pass', 'type' => 'end_pass', 'name' => '结束（通过）', 'config' => [], 'position' => ['x' => 0, 'y' => 300]],
        ], 'edges' => [['source' => 'start', 'target' => 'end_pass', 'port' => 'next']]];
    }

    private function flow(string $code): object
    {
        $f = DB::table('pf_flows')->where('flow_code', $code)->first();
        if ($f === null) {
            throw FlowException::notFound('流程不存在');
        }

        return $f;
    }

    /** 取草稿；没有草稿时基于最新已发布版本新建一份 */
    public function draft(string $code, ?int $actorId = null): array
    {
        $f = $this->flow($code);
        $d = DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'draft')->first();
        if ($d === null) {
            $last = DB::table('pf_flow_versions')->where('flow_code', $code)->orderByDesc('version')->first();
            DB::table('pf_flow_versions')->insert([
                'flow_code' => $code, 'version' => (int) ($last->version ?? 0) + 1, 'status' => 'draft', 'draft_key' => $code,
                'graph_json' => $last->graph_json ?? J::enc(self::blankGraph()), 'settings' => $last->settings ?? J::enc(FlowCompiler::DEFAULT_SETTINGS),
                'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $d = DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'draft')->first();
        }

        return $this->presentVersion($f, $d);
    }

    public function presentVersion(object $f, object $v, bool $withCompiled = false): array
    {
        $out = [
            'flow_code' => $f->flow_code, 'name' => $f->name, 'purpose' => $f->purpose, 'is_system_default' => (bool) $f->is_system_default,
            'version' => (int) $v->version, 'status' => $v->status, 'stop_new' => (bool) $v->stop_new,
            'graph' => J::dec($v->graph_json), 'settings' => FlowCompiler::settings(J::dec($v->settings)),
            'checksum' => $v->checksum, 'published_at' => $v->published_at, 'published_by' => $v->published_by, 'updated_at' => (string) $v->updated_at,
        ];
        if ($withCompiled) {
            $out['compiled'] = J::dec($v->compiled_json);
        }

        return $out;
    }

    public function saveDraft(string $code, array $in, int $actorId, ?string $ip): array
    {
        $f = $this->flow($code);
        $this->draft($code, $actorId);
        $d = DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'draft')->first();
        // 乐观锁：带了 updated_at 就校验，防止两人同时改同一草稿
        if (! empty($in['updated_at']) && (string) $in['updated_at'] !== (string) $d->updated_at) {
            throw FlowException::state('STALE_DRAFT', [], '草稿已被别人修改，请刷新后再改');
        }
        $upd = ['updated_at' => now()];
        if (isset($in['graph'])) {
            $upd['graph_json'] = J::enc((array) $in['graph']);
        }
        if (isset($in['settings'])) {
            $upd['settings'] = J::enc(FlowCompiler::settings((array) $in['settings']));
        }
        DB::table('pf_flow_versions')->where('id', $d->id)->update($upd);
        if (isset($in['name']) || array_key_exists('remark', $in)) {
            DB::table('pf_flows')->where('id', $f->id)->update(array_filter(['name' => $in['name'] ?? null, 'remark' => $in['remark'] ?? null], static fn ($v) => $v !== null) + ['updated_at' => now()]);
        }
        Audit::log($actorId, 'flow.draft.save', 'flow', $code, ['version' => $d->version], ['version' => $d->version], $ip);

        return $this->draft($code);
    }

    public function validate(string $code): array
    {
        $f = $this->flow($code);
        $d = DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'draft')->first();
        if ($d === null) {
            throw FlowException::state('NO_DRAFT', ['draft'], '没有草稿可校验');
        }
        $issues = (new FlowValidator($f->purpose, $code))->validate(J::dec($d->graph_json));

        return ['ok' => ! FlowValidator::hasErrors($issues), 'issues' => $issues];
    }

    public function publish(string $code, int $actorId, ?string $ip): array
    {
        $f = $this->flow($code);

        return DB::transaction(function () use ($f, $code, $actorId, $ip) {
            $d = DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'draft')->lockForUpdate()->first();
            if ($d === null) {
                throw FlowException::state('NO_DRAFT', ['draft'], '没有草稿可发布');
            }
            $graph = J::dec($d->graph_json);
            $issues = (new FlowValidator($f->purpose, $code))->validate($graph);
            if (FlowValidator::hasErrors($issues)) {
                throw new FlowException('VALIDATION_FAILED', '流程校验没通过', 422, ['errors' => ['graph' => array_column(array_filter($issues, static fn ($i) => $i['level'] === 'error'), 'message')], 'issues' => $issues]);
            }
            $compiled = FlowCompiler::compile($code, (int) $d->version, $f->purpose, $graph, J::dec($d->settings));
            DB::table('pf_flow_versions')->where('id', $d->id)->update([
                'status' => 'published', 'draft_key' => null, 'compiled_json' => J::enc($compiled), 'refs' => J::enc($compiled['refs']),
                'checksum' => $compiled['checksum'], 'published_by' => $actorId, 'published_at' => now(), 'updated_at' => now(),
            ]);
            $inFlight = DB::table('pf_instances')->where('flow_code', $code)->whereNotIn('status', self::TERMINAL)
                ->selectRaw('flow_version, COUNT(*) n')->groupBy('flow_version')->pluck('n', 'flow_version')->all();
            Audit::log($actorId, 'flow.publish', 'flow', $code, null, ['version' => (int) $d->version, 'checksum' => $compiled['checksum']], $ip);

            return [
                'flow_code' => $code, 'version' => (int) $d->version, 'checksum' => $compiled['checksum'], 'warnings' => array_values(array_filter($issues, static fn ($i) => $i['level'] === 'warning')),
                // 影响面：在途实例继续按各自版本跑完
                'in_flight' => array_map(static fn ($v, $n) => ['version' => (int) $v, 'count' => (int) $n], array_keys($inFlight), array_values($inFlight)),
            ];
        });
    }

    public function versions(string $code): array
    {
        $this->flow($code);

        return DB::table('pf_flow_versions')->where('flow_code', $code)->orderByDesc('version')->get()->map(fn ($v) => [
            'version' => (int) $v->version, 'status' => $v->status, 'stop_new' => (bool) $v->stop_new, 'published_at' => $v->published_at,
            'published_by' => $v->published_by, 'checksum' => $v->checksum, 'updated_at' => (string) $v->updated_at,
            'running_instances' => DB::table('pf_instances')->where('flow_code', $code)->where('flow_version', $v->version)->whereNotIn('status', self::TERMINAL)->count(),
        ])->all();
    }

    public function version(string $code, int $version): array
    {
        $f = $this->flow($code);
        $v = DB::table('pf_flow_versions')->where('flow_code', $code)->where('version', $version)->first();
        if ($v === null) {
            throw FlowException::notFound('版本不存在');
        }

        return $this->presentVersion($f, $v, true);
    }

    /** 基于 vN 新建草稿（已有草稿时覆盖草稿内容） */
    public function copyVersion(string $code, int $version, int $actorId, ?string $ip): array
    {
        $this->flow($code);
        $src = DB::table('pf_flow_versions')->where('flow_code', $code)->where('version', $version)->first();
        if ($src === null) {
            throw FlowException::notFound('版本不存在');
        }
        $this->draft($code, $actorId);
        DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'draft')
            ->update(['graph_json' => $src->graph_json, 'settings' => $src->settings, 'updated_at' => now()]);
        Audit::log($actorId, 'flow.copy', 'flow', $code, ['from' => $version], null, $ip);

        return $this->draft($code);
    }

    /** 归档：有在途实例时只能「停止新建」 */
    public function archive(string $code, int $version, int $actorId, ?string $ip): array
    {
        $this->flow($code);
        $v = DB::table('pf_flow_versions')->where('flow_code', $code)->where('version', $version)->first();
        if ($v === null || $v->status === 'draft') {
            throw FlowException::state($v->status ?? 'missing', ['published'], '只能归档已发布的版本');
        }
        $running = DB::table('pf_instances')->where('flow_code', $code)->where('flow_version', $version)->whereNotIn('status', self::TERMINAL)->count();
        $upd = $running > 0 ? ['stop_new' => true] : ['status' => 'archived', 'stop_new' => true];
        DB::table('pf_flow_versions')->where('id', $v->id)->update($upd + ['updated_at' => now()]);
        Audit::log($actorId, 'flow.archive', 'flow', $code, ['version' => $version, 'status' => $v->status], $upd, $ip);

        return ['version' => $version, 'status' => $upd['status'] ?? $v->status, 'stop_new' => true, 'running_instances' => $running];
    }

    /** 新实例用的版本：最新已发布且未停止新建 */
    public function liveVersion(string $code): ?object
    {
        return DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'published')->where('stop_new', false)->orderByDesc('version')->first();
    }

    /**
     * 试运行（不落库）：给定变量，沿图走一遍，返回经过的节点。
     * 人办理节点按 $choices[node_id]（出口名）走，缺省走 next/pass/paid；条件节点按变量求值（指标取 vars['metric.<key>']）。
     */
    public function dryRun(string $code, array $vars, array $choices, ?int $version = null): array
    {
        $f = $this->flow($code);
        $v = $version !== null
            ? DB::table('pf_flow_versions')->where('flow_code', $code)->where('version', $version)->first()
            : DB::table('pf_flow_versions')->where('flow_code', $code)->where('status', 'draft')->first() ?? $this->liveVersion($code);
        if ($v === null) {
            throw FlowException::notFound('没有可试运行的版本');
        }
        $graph = J::dec($v->graph_json);
        $issues = (new FlowValidator($f->purpose, $code))->validate($graph);
        if (FlowValidator::hasErrors($issues)) {
            return ['ok' => false, 'issues' => $issues, 'path' => []];
        }
        $c = FlowCompiler::compile($code, (int) $v->version, $f->purpose, $graph, J::dec($v->settings));
        $resolver = static fn (string $k) => $vars[$k] ?? null;
        $path = [];
        $visits = [];
        $cur = $c['start'];
        $end = null;
        for ($i = 0; $i < 200 && $cur !== null; $i++) {
            if (str_starts_with($cur, '__')) {
                $end = $cur;
                break;
            }
            $n = $c['nodes'][$cur];
            $visits[$cur] = ($visits[$cur] ?? 0) + 1;
            $path[] = ['id' => $cur, 'name' => $n['name'], 'type' => $n['type']];
            if (NodeTypes::isEnd($n['type'])) {
                $end = $n['type'];
                break;
            }
            if ($visits[$cur] > (int) $c['settings']['max_visits']) {
                $end = 'suspended(max_visits)';
                break;
            }
            if ($n['type'] === 'condition') {
                $to = null;
                foreach ($n['branches'] as $b) {
                    if ($b['when'] === null || $this->dryEval($b['when'], $vars, $resolver)) {
                        $to = $b['to'];
                        break;
                    }
                }
                $cur = $to;

                continue;
            }
            $port = $choices[$cur] ?? null;
            if ($port === null) {
                foreach (['next', 'pass', 'paid'] as $p) {
                    if (isset($n['outs'][$p])) {
                        $port = $p;
                        break;
                    }
                }
            }
            $cur = $n['outs'][$port] ?? null;
            if ($cur === '__next__') {
                $cur = $n['outs']['next'] ?? null;
            }
        }

        return ['ok' => true, 'issues' => $issues, 'path' => $path, 'end' => $end];
    }

    private function dryEval(array $tree, array $vars, callable $resolver): bool
    {
        // 试运行不查真实指标：把指标叶改写成变量叶 metric.<key>
        $rewrite = static function (array $g) use (&$rewrite): array {
            foreach ($g['items'] ?? [] as $i => $it) {
                if (isset($it['items'])) {
                    $g['items'][$i] = $rewrite($it);
                } elseif (isset($it['metric'])) {
                    $g['items'][$i] = ['var' => 'metric.'.$it['metric']] + $it;
                    unset($g['items'][$i]['metric']);
                }
            }

            return $g;
        };

        return app(RuleEvaluator::class)->evaluate($rewrite($tree), 0, false, $resolver)['passed'];
    }

    // ---------------- 绑定 ----------------

    public function bindings(): array
    {
        return DB::table('pf_bindings')->orderBy('role_type_code')->orderBy('purpose')->get()->map(fn ($b) => [
            'role_type_code' => $b->role_type_code, 'plan_code' => $b->plan_code, 'purpose' => $b->purpose, 'flow_code' => $b->flow_code, 'updated_at' => (string) $b->updated_at,
        ])->all();
    }

    /** @param list<array{role_type_code:string, plan_code?:string, purpose:string, flow_code:?string}> $rows */
    public function saveBindings(array $rows, int $actorId, ?string $ip): array
    {
        DB::transaction(function () use ($rows, $actorId, $ip): void {
            foreach ($rows as $r) {
                $where = ['role_type_code' => (string) $r['role_type_code'], 'plan_code' => (string) ($r['plan_code'] ?? ''), 'purpose' => (string) $r['purpose']];
                if (! isset(NodeTypes::PURPOSES[$where['purpose']]) || $where['purpose'] === 'fragment') {
                    throw FlowException::invalid(['purpose' => ['用途不对（片段不能单独绑定）']]);
                }
                $before = DB::table('pf_bindings')->where($where)->first();
                if (empty($r['flow_code'])) {
                    DB::table('pf_bindings')->where($where)->delete();
                } else {
                    $f = DB::table('pf_flows')->where('flow_code', (string) $r['flow_code'])->first();
                    if ($f === null || $f->purpose !== $where['purpose'] && ! ($where['purpose'] === 'add_role' && $f->purpose === 'onboard')) {
                        throw FlowException::invalid(['flow_code' => ['流程不存在或用途不匹配：'.$r['flow_code']]]);
                    }
                    DB::table('pf_bindings')->updateOrInsert($where, ['flow_code' => $f->flow_code, 'updated_by' => $actorId, 'updated_at' => now(), 'created_at' => $before->created_at ?? now()]);
                }
                Audit::log($actorId, 'flow.bind', 'flow_binding', implode(':', $where), $before, $r['flow_code'] ?? null, $ip);
            }
        });

        return $this->bindings();
    }

    /**
     * 查找流程：角色+套餐+用途 → 角色+用途 → 加身份退回到入驻绑定 → 平台默认（用途的系统内置流程）。
     */
    public function resolveFlowCode(string $role, ?string $plan, string $purpose): ?string
    {
        $tryPurposes = $purpose === 'add_role' ? ['add_role', 'onboard'] : [$purpose];
        foreach ($tryPurposes as $p) {
            foreach (($plan !== null && $plan !== '') ? [$plan, ''] : [''] as $pc) {
                $b = DB::table('pf_bindings')->where(['role_type_code' => $role, 'plan_code' => (string) $pc, 'purpose' => $p])->first();
                if ($b !== null) {
                    return $b->flow_code;
                }
            }
        }

        return DB::table('pf_flows')->where('purpose', $purpose)->where('is_system_default', true)->value('flow_code');
    }

    // ---------------- 申请表单 ----------------

    public function forms(): array
    {
        $out = [];
        foreach (DB::table('pf_forms')->orderBy('code')->orderByDesc('version')->get() as $f) {
            $out[$f->code] ??= ['code' => $f->code, 'name' => $f->name, 'latest_published_version' => null, 'has_draft' => false];
            if ($f->status === 'published' && $out[$f->code]['latest_published_version'] === null) {
                $out[$f->code]['latest_published_version'] = (int) $f->version;
            }
            if ($f->status === 'draft') {
                $out[$f->code]['has_draft'] = true;
            }
        }

        return array_values($out);
    }

    public function createForm(array $in, int $actorId, ?string $ip): array
    {
        $code = strtoupper((string) $in['code']);
        if (DB::table('pf_forms')->where('code', $code)->exists()) {
            throw FlowException::duplicate('表单编码已存在');
        }
        DB::table('pf_forms')->insert([
            'code' => $code, 'version' => 1, 'name' => (string) $in['name'], 'status' => 'draft',
            'form_schema' => J::enc((array) ($in['form_schema'] ?? [])), 'field_schema' => J::enc((array) ($in['field_schema'] ?? [])),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Audit::log($actorId, 'form.create', 'form', $code, null, $in, $ip);

        return $this->formDraft($code);
    }

    public function formDraft(string $code): array
    {
        $d = DB::table('pf_forms')->where('code', $code)->where('status', 'draft')->first();
        if ($d === null) {
            $last = DB::table('pf_forms')->where('code', $code)->orderByDesc('version')->first();
            if ($last === null) {
                throw FlowException::notFound('表单不存在');
            }
            DB::table('pf_forms')->insert([
                'code' => $code, 'version' => (int) $last->version + 1, 'name' => $last->name, 'status' => 'draft',
                'form_schema' => $last->form_schema, 'field_schema' => $last->field_schema, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $d = DB::table('pf_forms')->where('code', $code)->where('status', 'draft')->first();
        }

        return ['code' => $d->code, 'name' => $d->name, 'version' => (int) $d->version, 'status' => $d->status,
            'form_schema' => J::dec($d->form_schema), 'field_schema' => J::dec($d->field_schema), 'field_types' => FormSchema::TYPES];
    }

    public function saveFormDraft(string $code, array $in, int $actorId, ?string $ip): array
    {
        $this->formDraft($code);
        $upd = ['updated_at' => now()];
        foreach (['form_schema', 'field_schema'] as $k) {
            if (isset($in[$k])) {
                $upd[$k] = J::enc((array) $in[$k]);
            }
        }
        if (isset($in['name'])) {
            $upd['name'] = (string) $in['name'];
        }
        DB::table('pf_forms')->where('code', $code)->where('status', 'draft')->update($upd);
        Audit::log($actorId, 'form.draft.save', 'form', $code, null, null, $ip);

        return $this->formDraft($code);
    }

    public function publishForm(string $code, int $actorId, ?string $ip): array
    {
        $d = DB::table('pf_forms')->where('code', $code)->where('status', 'draft')->first();
        if ($d === null) {
            throw FlowException::state('NO_DRAFT', ['draft'], '没有草稿可发布');
        }
        $errs = FormSchema::validateSchema(J::dec($d->field_schema));
        if (J::dec($d->field_schema) === []) {
            $errs[] = '表单没有字段';
        }
        if ($errs !== []) {
            throw FlowException::invalid(['field_schema' => $errs]);
        }
        DB::table('pf_forms')->where('id', $d->id)->update(['status' => 'published', 'published_by' => $actorId, 'published_at' => now(), 'updated_at' => now()]);
        Audit::log($actorId, 'form.publish', 'form', $code, null, ['version' => (int) $d->version], $ip);

        return ['code' => $code, 'version' => (int) $d->version];
    }
}
