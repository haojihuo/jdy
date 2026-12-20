<?php

namespace App\Domain\CubeBuild\Plan;

use App\Domain\CubeBuild\Models\CubeBatch;
use App\Domain\CubeBuild\Models\CubeObject;
use App\Domain\CubeBuild\Models\CubeRun;
use App\Domain\CubeBuild\Models\CubeStep;

/**
 * 以前搭过什么、这次排了什么。恢复搭建时全靠它不重复建。
 *
 * 这次搭建里排过的都算数（不管做没做完）；以前的搭建只认真正保存成功的。
 */
final class History
{
    /** @var array<string, FormState> */
    public array $forms = [];

    /** @var array<string, array{ref: ?string, ready: bool, gone: bool}> 分组代号 => 情况 */
    public array $groups = [];

    public int $formBatches = 0;

    public int $flowBatches = 0;

    /** @param list<array<string, mixed>> $snapshotForms  @param list<array<string, mixed>> $snapshotGroups */
    private function __construct(private readonly Drawing $drawing, private readonly array $snapshotForms, private readonly array $snapshotGroups) {}

    /** @param int|null $until 只看这次搭建里排在这一批之前的（重排某一批时用） */
    public static function load(Drawing $drawing, array $snapshot, int $sessionId, int $systemId, ?CubeRun $run, ?int $until = null): self
    {
        $h = new self($drawing, array_values((array) ($snapshot['forms'] ?? [])), array_values((array) ($snapshot['groups'] ?? [])));
        foreach ($drawing->formKeys() as $key) {
            $h->forms[$key] = new FormState($drawing->formName($key));
        }

        $objects = CubeObject::query()->where('session_id', $sessionId)->where('system_app_id', $systemId)->orderBy('id')->get();
        $runs = CubeRun::query()->where('session_id', $sessionId)->where('system_app_id', $systemId)->when($run !== null, fn ($q) => $q->where('id', '<=', $run->id))->orderBy('id')->pluck('id')->all();
        $batches = $runs === [] ? collect() : CubeBatch::query()->whereIn('run_id', $runs)->orderBy('run_id')->orderBy('seq')->get();
        $steps = $runs === [] ? collect() : CubeStep::query()->whereIn('run_id', $runs)->where('status', '!=', 'void')->orderBy('seq')->orderBy('id')->get(['id', 'batch_id', 'action', 'params_json', 'status'])->groupBy('batch_id');

        foreach ($batches as $batch) {
            $current = $run !== null && $batch->run_id === $run->id;
            if ($current && $until !== null && $batch->seq >= $until) {
                continue;
            }
            $h->batch($batch, $current, self::plain($steps->get($batch->id) ?? []));
        }
        foreach ($objects as $object) {
            $h->object($object);
        }
        $h->adoptForms();

        return $h;
    }

    /** @return list<array{action: string, params: array<string, mixed>, status: string}> */
    public static function plain(iterable $steps): array
    {
        $out = [];
        foreach ($steps as $s) {
            $out[] = ['action' => (string) $s->action, 'params' => $s->params_json ?? [], 'status' => (string) $s->status];
        }

        return $out;
    }

    /** 分组能不能用：true 可以放进去，false 放最外层 */
    public function groupUsable(?string $key): bool
    {
        return $key !== null && isset($this->groups[$key]) && ! $this->groups[$key]['gone'];
    }

    /** @return array{column_id: int, name: string}|null 人已经建好的同名分组 */
    public function humanGroup(string $name): ?array
    {
        foreach ($this->snapshotGroups as $g) {
            if (trim((string) ($g['name'] ?? '')) === $name && ($g['origin'] ?? '') !== 'ai') {
                return ['column_id' => (int) $g['column_id'], 'name' => $name];
            }
        }

        return null;
    }

    private function batch(CubeBatch $batch, bool $current, array $steps): void
    {
        $key = (string) ($batch->target_json['key'] ?? '');
        $alive = ! in_array($batch->status, ['void', 'retracted'], true);

        if ($batch->kind === 'structure') {
            if ($current && $batch->status !== 'void') {
                $this->groups[$key] = ['ref' => (string) $batch->ref, 'ready' => $batch->status === 'done', 'gone' => ! $alive];
            }

            return;
        }
        if ($batch->kind === 'approval') {
            $state = $this->forms[(string) ($batch->target_json['form'] ?? '')] ?? null;
            $landed = array_filter($steps, static fn (array $s): bool => $s['action'] === 'approval.save_draft' && $s['status'] === 'done') !== [];
            if ($state !== null && ($landed || ($current && $batch->status !== 'void') || $batch->status === 'retracted')) {
                $state->flowPlanned = true;
                $this->flowBatches += $current ? 1 : 0;
            }

            return;
        }

        $state = $this->forms[$key] ?? null;
        if ($state === null || $batch->kind !== 'form') {
            return;
        }
        if ($batch->status === 'retracted') {
            // 补存的那一批撤回，只是这次补的不要了；整张撤回才是不要这张表单
            $state->gone = $state->gone || ! $state->saved;
        }
        $saved = $batch->status === 'done' || array_filter($steps, static fn (array $s): bool => $s['action'] === 'form.save' && $s['status'] === 'done') !== [];
        if (! $saved && (! $current || ! $alive)) {
            return;
        }

        if ($current && $alive) {
            $state->status = (string) $batch->status;
            $state->ref = (string) $batch->ref;
            $state->count++;
            $this->formBatches++;
        }
        $state->saved = $state->saved || $saved;
        $settled = $saved ? array_values(array_filter($steps, static fn (array $s): bool => ! in_array($s['status'], ['pending', 'issued'], true))) : $steps;
        $state->canvas = Canvas::replay($settled, $state->canvas);
        $state->canvas->load($batch->fields_json ?? []);
        foreach ($batch->refs_json ?? [] as $code => $id) {
            if (isset($state->canvas->fields[$code]) && is_string($id) && empty($state->canvas->fields[$code]['id'])) {
                $state->canvas->fields[$code]['id'] = $id;
            }
        }
    }

    private function object(CubeObject $object): void
    {
        $key = (string) $object->obj_key;

        if ($object->kind === 'group') {
            $known = $this->groups[$key] ?? ['ref' => null, 'ready' => false, 'gone' => false];
            if ($object->removed || $object->withdrawn) {
                $this->groups[$key] = ['ref' => null, 'ready' => false, 'gone' => true];
            } elseif ($object->real_id !== null) {
                $this->groups[$key] = ['ready' => true] + $known;
            }

            return;
        }
        $state = $this->forms[$key] ?? null;
        if ($object->kind !== 'form' || $state === null) {
            return;
        }
        $state->columnId = $object->real_id;
        $state->gone = $state->gone || $object->removed || $object->withdrawn;
        $state->human = $object->origin === 'human';

        if ($state->human) {
            $this->fromSnapshot($state, $object->fields_json ?? []);
        } elseif ($state->saved = $state->saved || $object->version_id !== null) {
            if (! $state->busy()) {
                $state->canvas->load($object->fields_json ?? []);
                $this->latest($state, $key);
            }
        }
        if (! $state->human && $object->name !== null && $object->name !== '' && $state->saved) {
            $state->name = (string) $object->name;
        }
    }

    /** 保存以后人可能又改过：以系统里最新的一版为准，再去比还差什么 */
    private function latest(FormState $state, string $key): void
    {
        foreach ($this->snapshotForms as $f) {
            if ((int) ($f['column_id'] ?? 0) === $state->columnId && is_array($f['fields'] ?? null) && $f['fields'] !== []) {
                $refs = array_filter(array_map(static fn (array $x): mixed => $x['id'] ?? null, $state->canvas->fields), 'is_string');
                $wanted = $this->drawing->drawn($key) ? $this->drawing->form($key)['fields'] : [];
                $state->canvas = (new CanvasMerge)->merge($state->canvas, ['fields' => $f['fields']], $refs, $wanted);
            }
        }
    }

    /** 系统里人已经建好的同名表单：引用，不重建 */
    private function adoptForms(): void
    {
        $mine = array_filter(array_map(static fn (FormState $s): ?int => $s->human ? null : $s->columnId, $this->forms));

        foreach ($this->forms as $state) {
            if ($state->human || $state->status !== null || $state->saved || $state->columnId !== null || $state->gone) {
                continue;
            }
            foreach ($this->snapshotForms as $f) {
                if (trim((string) ($f['name'] ?? '')) === $state->name && ($f['origin'] ?? '') !== 'ai' && ! in_array((int) $f['column_id'], $mine, true)) {
                    $state->human = true;
                    $state->columnId = (int) $f['column_id'];
                    $this->fromSnapshot($state, []);

                    break;
                }
            }
        }
    }

    /** 人建的表单有哪些字段，以系统现状为准；标题和图纸一样的用图纸的代号，其余另给代号 */
    private function fromSnapshot(FormState $state, array $stored): void
    {
        $key = (string) array_search($state, $this->forms, true);
        $rows = [];
        foreach ($this->snapshotForms as $f) {
            if ((int) ($f['column_id'] ?? 0) === $state->columnId) {
                $rows = is_array($f['fields'] ?? null) ? $f['fields'] : [];
                $state->name = (string) ($f['name'] ?? $state->name);
            }
        }
        $codes = $this->drawing->drawn($key) ? array_column(array_filter($this->drawing->form($key)['fields'], static fn (array $f): bool => $f['parent'] === null), 'code', 'label') : [];
        $map = [];
        foreach ($rows as $row) {
            if (($row['parent'] ?? null) === null && ($label = trim((string) ($row['label'] ?? ''))) !== '') {
                $map[$codes[$label] ?? 'has_'.substr(md5((string) $row['id']), 0, 10)] = ['label' => $label, 'type' => (string) $row['type'], 'parent' => null, 'id' => (string) $row['id'], 'human' => true];
            }
        }
        $state->canvas = new Canvas;
        $state->canvas->load($map !== [] ? $map : $stored);
    }
}
