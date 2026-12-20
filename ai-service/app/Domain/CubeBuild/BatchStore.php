<?php

namespace App\Domain\CubeBuild;

use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeObject;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeStep;

/** 批和步骤的存取：校验后入库、把代号换成真实编号、整理成前端要的样子。都在 LeaseService::within 的事务里用。 */
class BatchStore
{
    /** @param array<string, mixed> $plan 规划方给的一批 */
    public function append(CubeRun $run, array $plan): CubeBatch
    {
        $target = is_array($plan['target'] ?? null) ? $plan['target'] : [];
        $ref = is_string($plan['ref'] ?? null) && $plan['ref'] !== '' ? mb_substr($plan['ref'], 0, 100) : (is_string($target['kind'] ?? null) && is_string($target['key'] ?? null) ? mb_substr($target['kind'].':'.$target['key'], 0, 100) : 'bad:'.bin2hex(random_bytes(4)));
        $existing = CubeBatch::query()->where('run_id', $run->id)->where('ref', $ref)->first();
        if ($existing !== null) {
            return $existing;
        }
        $plan['fields'] = self::cleanFields($plan['fields'] ?? null);
        $first = $plan['steps'][0]['action'] ?? null;
        $known = is_string($target['kind'] ?? null) && is_string($target['key'] ?? null) ? $this->find($run, $target['kind'], $target['key']) : null;
        $already = false;
        if ($known !== null && in_array($first, ['tree.newForm', 'tree.addGroup'], true)) {
            if ($known->removed || $known->withdrawn) {
                // 以前删过或撤回过，这次人在清单里又确认要：算新的一代，防重复编号也跟着换
                $known->update(['removed' => false, 'withdrawn' => false, 'real_id' => null, 'generation' => $known->generation + 1, 'fields_json' => [], 'version_id' => null, 'version_mark' => null, 'origin' => 'ai']);
            } elseif ($known->real_id !== null && ($known->version_id !== null || $known->kind === 'group')) {
                $already = true; // 上一次已经搭好并保存了
            } elseif ($known->real_id !== null) {
                // 上一次只建了个空表单就停了：接着用它，不再建第二张
                $plan['steps'][0]['action'] = 'tree.openForm';
                $plan['steps'][0]['params'] = ['column_id' => $known->real_id];
                $plan['steps'][0]['say'] = '打开上次没搭完的「'.mb_substr((string) $known->name, 0, 60).'」';
                $known->update(['fields_json' => []]);
            }
        }
        if ($known !== null && $first === 'approval.open' && $known->real_id !== null && ! $known->removed && ! $known->withdrawn) {
            $already = true; // 审批流草稿上一次已经存过，再排一遍会在上面多加节点
        }
        $problems = $already ? [] : $this->validate($run, $plan);
        $seq = (int) CubeBatch::query()->where('run_id', $run->id)->max('seq') + 1;
        $title = is_string($plan['title'] ?? null) && $plan['title'] !== '' ? $plan['title'] : (string) ($target['name'] ?? '这一项');
        $batch = CubeBatch::query()->create([
            'company_id' => $run->company_id, 'run_id' => $run->id, 'seq' => $seq, 'ref' => $ref, 'plan_version' => $run->plan_version,
            'kind' => is_string($plan['kind'] ?? null) ? mb_substr($plan['kind'], 0, 16) : 'form', 'title' => mb_substr($title, 0, 120),
            'pace' => in_array($plan['pace'] ?? '', ['slow', 'normal', 'fast'], true) ? $plan['pace'] : 'normal',
            'status' => $already ? 'done' : ($problems === [] ? 'pending' : 'parked'),
            'target_json' => $target, 'depends_json' => array_values(array_filter((array) ($plan['depends_on'] ?? []), 'is_string')),
            'base_json' => is_array($plan['base'] ?? null) ? $plan['base'] : [], 'fields_json' => is_array($plan['fields'] ?? null) ? $plan['fields'] : [],
            'refs_json' => [], 'written_json' => [],
            'error' => $problems === [] ? null : mb_substr('这一项的步骤不合规矩，先放着没做：'.implode('；', $problems), 0, 300),
        ]);
        if ($problems === [] && ! $already) {
            $this->addSteps($run, $batch, $plan['steps'], 1);
            $this->object($run, $target['kind'], $target['key'], [
                'name' => $target['name'], 'fields_json' => ($this->find($run, $target['kind'], $target['key'])?->fields_json ?? []) + $batch->fields_json,
            ]);
        }
        CubeEvents::emit($run, $problems === [] ? 'plan.batch' : 'batch.parked', ['batch_id' => $batch->uid(), 'title' => $batch->title, 'message' => $batch->error]);

        return $batch;
    }

    /**
     * 登记人已经建好的同名分组、表单，让后面的步骤能引用（契约 37 · 6.13）。编号必须在刚读到的系统现状里，而且类型对得上；
     * 登记成 origin=human，之后只能引用、不能改。AI 自己建的同一个东西不改成 human。
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function adopt(CubeRun $run, mixed $items, array $snapshot): void
    {
        foreach (is_array($items) ? $items : [] as $a) {
            $kind = $a['kind'] ?? null;
            if (! is_array($a) || ! in_array($kind, ['group', 'form'], true) || ! ActionCatalog::key($a['key'] ?? null)) {
                continue;
            }
            $real = null;
            foreach ($snapshot[$kind === 'group' ? 'groups' : 'forms'] ?? [] as $c) {
                $real = $c['column_id'] === ($a['column_id'] ?? null) ? $c : $real;
            }
            $known = $this->find($run, $kind, $a['key']);
            // 这次已经安排 AI 建同一个代号：不能半路把它变成人建的那张，否则后面的保存会写到人的表单上
            $planned = CubeBatch::query()->where('run_id', $run->id)->whereNotIn('status', ['void', 'retracted'])->get()
                ->contains(static fn ($b) => ($b->target_json['kind'] ?? '') === $kind && ($b->target_json['key'] ?? '') === $a['key']);
            if ($real === null || $planned || ($known !== null && $known->real_id !== null && ! $known->removed)
                || CubeObject::query()->where('session_id', $run->session_id)->where('real_id', $real['column_id'])->where('origin', 'ai')->exists()) {
                continue;
            }
            $this->object($run, $kind, $a['key'], ['name' => mb_substr($real['name'], 0, 120), 'real_id' => $real['column_id'], 'origin' => 'human', 'removed' => false, 'withdrawn' => false]);
        }
    }

    /** 规划方给的字段表：别的键原样留着；mine（AI 自己加的）只有后台能写 @return array<string, array<string, mixed>> */
    public static function cleanFields(mixed $fields): array
    {
        $out = [];
        foreach (is_array($fields) ? $fields : [] as $k => $f) {
            if (ActionCatalog::key($k) && is_array($f)) {
                $id = $f['id'] ?? null;
                unset($f['mine']);
                $extra = array_diff_key($f, array_flip(['label', 'type', 'parent', 'id']));
                $out[$k] = [
                    'label' => mb_substr((string) ($f['label'] ?? ''), 0, 100), 'type' => mb_substr((string) ($f['type'] ?? ''), 0, 32),
                    'parent' => is_string($f['parent'] ?? null) ? $f['parent'] : null, 'id' => is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1 ? $id : null,
                ] + (strlen((string) json_encode($extra)) <= 4000 ? $extra : []);
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $plan  @return list<string> */
    public function validate(CubeRun $run, array $plan): array
    {
        return BatchValidator::check($plan, $run->system_app_id, function (string $kind, string $key) use ($run): ?array {
            $o = $this->find($run, $kind, $key);

            return $o === null || $o->removed || $o->withdrawn ? null : ['fields' => $o->fields_json ?? [], 'column_id' => $o->real_id, 'origin' => $o->origin];
        });
    }

    /** @param list<array<string, mixed>> $steps */
    public function addSteps(CubeRun $run, CubeBatch $batch, array $steps, int $fromSeq): void
    {
        foreach ($steps as $i => $s) {
            $seq = $fromSeq + $i;
            CubeStep::query()->create([
                'company_id' => $run->company_id, 'run_id' => $run->id, 'batch_id' => $batch->id,
                'uid' => $batch->uid().'s'.$seq.'v'.$batch->plan_version, 'seq' => $seq, 'plan_version' => $batch->plan_version,
                'action' => $s['action'], 'params_json' => $s['params'] ?? [], 'writes' => ActionCatalog::writes($s['action']),
                'risk' => ($s['risk'] ?? '') === 'high' ? 'high' : 'normal', 'say' => mb_substr(trim($s['say']), 0, 120),
                'why' => is_string($s['why'] ?? null) ? mb_substr($s['why'], 0, 200) : null, 'rule_json' => self::rule($s['rule'] ?? null),
            ]);
        }
    }

    /** 「已自动检查」「参考了」以外的说法一律不收，免得把参考说成检查过 */
    private static function rule(mixed $r): ?array
    {
        if (! is_array($r) || ! is_string($r['label'] ?? null) || ! in_array($r['check'] ?? null, ['checked', 'noted'], true)) {
            return null;
        }

        return ['id' => is_int($r['id'] ?? null) ? $r['id'] : null, 'label' => mb_substr($r['label'], 0, 60), 'source' => is_string($r['source'] ?? null) ? mb_substr($r['source'], 0, 20) : null, 'check' => $r['check']];
    }

    public function find(CubeRun $run, string $kind, string $key): ?CubeObject
    {
        return CubeObject::query()->where('session_id', $run->session_id)->where('system_app_id', $run->system_app_id)->where('kind', $kind)->where('obj_key', $key)->first();
    }

    /** @param array<string, mixed> $values 建或更新一条代号记录 */
    public function object(CubeRun $run, string $kind, string $key, array $values = []): CubeObject
    {
        $o = $this->find($run, $kind, $key) ?? new CubeObject([
            'company_id' => $run->company_id, 'system_app_id' => $run->system_app_id, 'session_id' => $run->session_id, 'kind' => $kind, 'obj_key' => $key, 'generation' => 1, 'origin' => 'ai',
        ]);
        $o->fill($values)->save();

        return $o;
    }

    public function target(CubeRun $run, CubeBatch $batch): ?CubeObject
    {
        return $this->find($run, (string) $batch->target_json['kind'], (string) $batch->target_json['key']);
    }

    /** 这一批落在哪个栏目上（审批流 = 所属表单的栏目） */
    public function columnId(CubeRun $run, CubeBatch $batch): ?int
    {
        $o = $batch->kind === 'approval' ? $this->find($run, 'form', (string) ($batch->target_json['form'] ?? '')) : $this->target($run, $batch);

        return $o?->real_id;
    }

    /** 按顺序取当前有效的步骤 @return list<CubeStep> */
    public function steps(CubeBatch $batch, bool $withVoid = false): array
    {
        return CubeStep::query()->where('batch_id', $batch->id)->when(! $withVoid, fn ($q) => $q->where('status', '!=', 'void'))->orderBy('seq')->orderBy('id')->get()->all();
    }

    /**
     * 参数里的代号换成真实编号。还没有真实编号 = 前面那张没做成，返回 null。
     *
     * @return array<string, mixed>|null
     */
    public function resolve(CubeRun $run, CubeStep $step): ?array
    {
        $missing = false;
        $walk = function (mixed $v) use (&$walk, &$missing, $run): mixed {
            if (! is_array($v)) {
                return $v;
            }
            if (($key = ActionCatalog::ref($v, 'column')) !== null) {
                $o = $this->find($run, 'form', $key);
                $missing = $missing || $o?->real_id === null || $o->removed;

                return $o?->real_id;
            }
            if (($key = ActionCatalog::ref($v, 'field')) !== null) {
                [$form, $field] = explode('.', $key, 2);
                $id = $this->find($run, 'form', $form)?->fields_json[$field]['id'] ?? null;
                $missing = $missing || $id === null;

                return $id;
            }

            return array_map($walk, $v);
        };
        $params = $walk($step->params_json ?? []);
        if ($step->action === 'field.setSource') {
            $params['column_id'] ??= $this->find($run, 'form', (string) $params['form'])?->real_id;
            $missing = $missing || $params['column_id'] === null;
        }

        return $missing ? null : $params;
    }

    /** @return array<string, mixed>|null null = 有代号对不上真实编号 */
    public function present(CubeRun $run, CubeBatch $batch, bool $recovered = false): ?array
    {
        $steps = [];
        $groups = [];
        foreach ($this->steps($batch) as $s) {
            if ($s->action === 'tree.newForm' && isset($s->params_json['group'])) {
                // 分组可能是上次建的、人建的，或者页面刷新过：引擎手上没有编号，这里一起给
                $groups[$s->params_json['group']] = $this->find($run, 'group', $s->params_json['group'])?->real_id;
            }
            $params = $s->settled() ? ($this->resolve($run, $s) ?? $s->params_json) : $this->resolve($run, $s);
            if ($params === null) {
                return null;
            }
            $steps[] = array_filter([
                'id' => $s->uid, 'seq' => $s->seq, 'action' => $s->action, 'params' => (object) $params, 'writes' => $s->writes, 'risk' => $s->risk, 'status' => $s->status,
                'say' => $s->say, 'why' => $s->why, 'rule' => $s->rule_json,
            ], static fn ($v) => $v !== null);
        }

        return $this->brief($run, $batch) + [
            'base' => (object) ($batch->base_json ?? []), 'fields' => (object) ($batch->fields_json ?? []), 'steps' => $steps,
            'refs' => (object) (($batch->refs_json ?? []) + array_filter($groups)), 'written' => (object) ($batch->written_json ?? []), 'recovered' => $recovered,
        ];
    }

    /** @return array<string, mixed> 不含步骤 */
    public function brief(CubeRun $run, CubeBatch $batch): array
    {
        $bySeq = CubeBatch::query()->where('run_id', $run->id)->pluck('seq', 'ref');

        return [
            'id' => $batch->uid(), 'seq' => $batch->seq, 'plan_version' => $batch->plan_version, 'kind' => $batch->kind, 'title' => $batch->title, 'status' => $batch->status,
            'pace' => $batch->pace, 'target' => ['column_id' => $this->columnId($run, $batch)] + $batch->target_json,
            'depends_on' => array_values(array_filter(array_map(static fn ($r) => isset($bySeq[$r]) ? 'r'.$run->id.'b'.$bySeq[$r] : null, $batch->depends_json ?? []))),
            'error' => $batch->error,
        ];
    }

    /** @return array<string, mixed> */
    public function presentRun(CubeRun $run): array
    {
        $batches = CubeBatch::query()->where('run_id', $run->id)->get(['kind', 'status']);
        $count = static fn (?string $kind, ?string $status = null): int => $batches->filter(static fn ($b) => ($kind === null || $b->kind === $kind) && ($status === null || $b->status === $status))->count();
        $steps = CubeStep::query()->where('run_id', $run->id)->where('status', '!=', 'void');

        return [
            'id' => $run->id, 'system_app_id' => $run->system_app_id, 'session_id' => $run->session_id, 'status' => $run->status,
            'pause_reason' => $run->pause_reason, 'pause_text' => $run->pause_text, 'plan_version' => $run->plan_version, 'plan_complete' => $run->plan_complete, 'speed' => $run->speed,
            'progress' => [
                'batches_total' => $count(null), 'batches_done' => $count(null, 'done'), 'forms_total' => $count('form'), 'forms_done' => $count('form', 'done'),
                'flows_total' => $count('approval'), 'flows_done' => $count('approval', 'done'),
                'steps_total' => (clone $steps)->count(), 'steps_done' => (clone $steps)->whereIn('status', ['done', 'skipped', 'taken_over'])->count(),
            ],
            'replans' => ['free_used' => $run->free_replans, 'free_limit' => (int) config('cube_build.free_replans', 3)],
            'started_at' => $run->started_at?->toIso8601String(), 'finished_at' => $run->finished_at?->toIso8601String(),
        ];
    }
}
