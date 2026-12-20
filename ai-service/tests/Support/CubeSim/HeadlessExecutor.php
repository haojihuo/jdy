<?php

namespace Tests\Support\CubeSim;

use Closure;

/**
 * 模拟执行器（契约 37 第 6 节）：没有浏览器，照前端引擎的规矩领步骤、动内存里的画布、领凭证、经网关保存、交回执。
 * 不依赖框架：phpunit 里直接调接口，真 HTTP 走查时走网络，跑的是同一份代码。
 */
final class HeadlessExecutor
{
    /** @var array{token: string, epoch: int}|null */
    public ?array $lease = null;

    public ?int $run = null;

    /** @var list<array<string, mixed>> 画布。认不出的键原样留着 */
    public array $canvas = [];

    public ?int $open = null;

    public ?int $base = null;

    public string $title = '';

    /** @var array<string, string> 代号 → 编号 */
    public array $ids = [];

    /** @var array{column: int, id: int|null, nodes: list<array<string, mixed>>}|null */
    public ?array $flow = null;

    /** @var list<array<string, mixed>> 领到过的批 */
    public array $batches = [];

    /** @var list<string> */
    public array $changes = [];

    /** @var list<array<string, mixed>> 还没交的回执 */
    public array $queue = [];

    public ?string $halted = null;

    /** 每一步动手前调：返回 halt 就地停住（像关掉浏览器）；返回一批就换着做 */
    public ?Closure $before = null;

    /** 不知道结果时等多久再查 */
    public ?Closure $sleep = null;

    /**
     * @param  Closure(string, string, array<string, mixed>): array{0: int, 1: array<mixed>}  $api  搭建接口
     * @param  Closure(string, string, array<string, mixed>, ?string): array{0: int, 1: array<mixed>}  $gateway  平台接口，最后一个参数是凭证
     */
    public function __construct(private readonly Closure $api, private readonly Closure $gateway, public readonly int $app) {}

    /** @return array<string, mixed> */
    public function call(string $method, string $path, array $body = []): array
    {
        [$status, $json] = ($this->api)($method, $path, $body);
        if ($status >= 400) {
            throw new SimRefused((string) ($json['code'] ?? 'HTTP_'.$status), $status, (string) ($json['message'] ?? ''));
        }

        return $json['data'] ?? [];
    }

    private float $renewed = 0.0;

    /** @return array<string, mixed> */
    private function owned(string $path, array $body = []): array
    {
        // 真跑时和页面一样 10 秒续一次；用例里时间是假的，不受影响
        if (microtime(true) - $this->renewed > 10) {
            $this->renewed = microtime(true);
            $this->call('POST', "systems/{$this->app}/lease/renew", ['lease' => array_intersect_key((array) $this->lease, ['token' => 1, 'epoch' => 1])]);
        }
        return $this->call('POST', "runs/{$this->run}/{$path}", ['lease' => array_intersect_key((array) $this->lease, ['token' => 1, 'epoch' => 1])] + $body);
    }

    /** 打开系统、拿执行权、看清单、点开始 @return array<string, mixed> 清单 */
    public function start(string $tab = 'tab-0123456789abcdef'): array
    {
        $this->acquire($tab);
        $session = $this->call('POST', "systems/{$this->app}/open")['session_id'];
        $list = $this->call('POST', "systems/{$this->app}/preview", ['session_id' => $session]);
        $this->run = $this->call('POST', 'runs', ['system_app_id' => $this->app, 'session_id' => $session, 'speed' => 'fast', 'client_id' => bin2hex(random_bytes(8)), 'lease' => $this->lease])['run']['id'];

        return $list;
    }

    public function acquire(string $tab = 'tab-0123456789abcdef', bool $takeover = false): void
    {
        $this->renewed = microtime(true);
        $this->lease = $this->call('POST', "systems/{$this->app}/lease", ['tab' => $tab, 'token' => $this->lease['token'] ?? null, 'takeover' => $takeover]);
    }

    /** 像刷新页面一样：画布没了，重新拿执行权接着搭 */
    public function reload(): void
    {
        [$this->canvas, $this->open, $this->base, $this->title, $this->ids, $this->flow, $this->queue, $this->halted] = [[], null, null, '', [], null, [], null];
        $this->acquire();
        $this->changes = [...$this->changes, ...$this->owned('resume')['changes']];
    }

    /** 一直搭到没有可领的 @return string 停下的原因：done / drawing / paused / halt / stop 的错误码 */
    public function build(bool $fresh = false): string
    {
        for ($i = 0; $i < 300; $i++) {
            $got = $this->owned('claim', $fresh ? ['fresh' => true] : []);
            $fresh = false;
            if ($got['batch'] === null) {
                return $got['wait']['reason'];
            }
            $this->play($got['batch']);
            if ($this->halted !== null) {
                return $this->halted;
            }
        }
        throw new \RuntimeException('一直领不完');
    }

    /** @param array<string, mixed> $batch */
    public function play(array $batch): void
    {
        restart:
        $this->batches[] = $batch;
        $this->groups = array_filter((array) $batch['refs'], 'is_int');
        $this->ids = array_filter(array_map(static fn ($f) => $f['id'] ?? null, (array) $batch['fields']), 'is_string') + array_filter((array) $batch['refs'], 'is_string');
        foreach ($batch['steps'] as $step) {
            if (! in_array($step['status'], ['pending', 'issued', 'failed'], true)) {
                continue;
            }
            $turn = $this->before === null ? null : ($this->before)($batch, $step, $this);
            if ($turn === 'halt') {
                $this->halted = 'halt';

                return;
            }
            $next = is_array($turn) ? $turn : $this->step($batch, $step);
            if (isset($next['steps'])) {
                $batch = $next;

                goto restart;
            }
            if ($next === ['next_batch'] || $this->halted !== null) {
                return;
            }
        }
        $this->flush();
    }

    /** @return array<string, mixed> 空 = 接着做；带 steps = 换成这一批；['next_batch'] = 这批不做了 */
    private function step(array $batch, array $step): array
    {
        if (! $step['writes']) {
            $this->queue[] = ['id' => $step['id'], 'status' => 'done', 'ms' => 1, 'refs' => $this->draw($step['action'], (array) $step['params'])];

            return count($this->queue) >= 20 ? $this->follow($batch, $step, $this->flush()) : [];
        }
        $next = $this->follow($batch, $step, $this->flush());

        return $next !== [] || $this->halted !== null ? $next : $this->write($batch, $step);
    }

    /** @return array<string, mixed> */
    private function write(array $batch, array $step): array
    {
        try {
            $ticket = $this->owned("steps/{$step['id']}/ticket", $this->base !== null && $step['action'] === 'form.save' ? ['base' => $this->base] : [])['ticket'];
        } catch (SimRefused $e) {
            if ($e->errorCode === 'CUBE_BASE_STALE') {
                return $this->replan($batch, 'conflict');
            }
            throw $e;
        }
        [$status, $json, $seen] = $this->save($step, $ticket);
        $error = match (true) {
            $status < 300 => null,
            $status === 409 => 'CONFLICT',
            $status === 403 => 'FORBIDDEN',
            $status >= 500 => 'TIMEOUT',
            default => 'INVALID',
        };
        $answer = $this->owned('receipts', ['receipts' => [['id' => $step['id'], 'status' => $error === null ? 'done' : 'failed', 'observed' => $seen] + ($error === null ? [] : ['error' => ['code' => $error, 'message' => (string) ($json['message'] ?? '')]])]]);

        return $this->follow($batch, $step, $answer['next']);
    }

    /** 照后台说的下一步做 @param array<string, mixed> $next  @return array<string, mixed> */
    private function follow(array $batch, array $step, array $next): array
    {
        switch ($next['action']) {
            case 'continue':
                return [];
            case 'verify':
                for ($i = 0; $i < 10; $i++) {
                    $v = $this->owned("steps/{$next['step_id']}/verify");
                    if ($v['state'] === 'unknown') {
                        $this->sleep === null ? null : ($this->sleep)((int) ($v['retry_ms'] ?? 1000));

                        continue;
                    }
                    if ($v['state'] === 'done') {
                        $this->landed($step['action'], $v);

                        return [];
                    }

                    return $v['state'] === 'conflict' ? $this->replan($batch, 'conflict') : $this->write($batch, $step);
                }
                throw new \RuntimeException('一直查不到结果');
            case 'retry':
                return $step['writes'] ? $this->write($batch, $step) : [];
            case 'replan':
                return $this->replan($batch, $next['reason']);
            case 'next_batch':
                return ['next_batch'];
            default:
                $this->halted = (string) ($next['code'] ?? 'stop');

                return [];
        }
    }

    /** @return array<string, mixed> */
    public function replan(array $batch, string $reason, bool $withCanvas = true): array
    {
        $this->flush();
        if ($reason === 'conflict' && $withCanvas && $batch['kind'] === 'form' && $this->open !== null) {
            $this->load($this->open); // 别人存过：先照最新的打开，再报画布
        }
        $got = $this->owned('replan', ['batch_id' => $batch['id'], 'reason' => $reason] + ($withCanvas && $batch['kind'] === 'form' ? ['current' => $this->current()] : []));
        $this->changes = [...$this->changes, ...$got['changes']];
        if ($got['next']['action'] === 'stop') {
            $this->halted = 'ask';

            return [];
        }

        return $got['next']['action'] === 'next_batch' ? ['next_batch'] : ($got['batch'] ?? []);
    }

    /** @return array<string, mixed> 后台说的下一步 */
    public function flush(): array
    {
        if ($this->queue === []) {
            return ['action' => 'continue'];
        }
        [$sent, $this->queue] = [$this->queue, []];

        return $this->owned('receipts', ['receipts' => $sent])['next'];
    }

    /** @return array<string, mixed> 报给后台的画布现状 */
    public function current(): array
    {
        return ['title' => $this->title, 'fields' => array_map(static fn ($f) => [
            'id' => $f['id'], 'label' => $f['label'], 'type' => $f['type'], 'required' => $f['required'] ?? false, 'parent' => $f['parentId'] ?? null,
            'options' => array_column($f['specialSettings']['options'] ?? [], 'label'), 'span' => $f['span'] ?? null, 'description' => $f['description'] ?? '', 'placeholder' => $f['placeholder'] ?? '',
            'visible' => $f['visible'] ?? true, 'readonly' => $f['readonly'] ?? false, 'formula' => $f['formula'] ?? '',
        ], $this->canvas)];
    }

    // ---------- 动画布 ----------

    private function load(int $column): void
    {
        $def = $this->read('forms/designer/definitions', ['system_id' => $this->app, 'column_id' => $column], true);
        [$this->open, $this->base, $this->canvas] = [$column, $def['definition']['id'] ?? null, $def['schema']['fieldSchema'] ?? []];
        foreach ($this->columns() as $c) {
            $this->title = $c['id'] === $column ? $c['name'] : $this->title;
        }
    }

    /** @return array<string, string> 新东西的代号 → 编号 */
    private function draw(string $action, array $p): array
    {
        if ($action === 'tree.openForm') {
            $this->load($p['column_id']);

            return [];
        }
        if (str_starts_with($action, 'approval.')) {
            return $this->approval($action, $p);
        }
        if ($action === 'field.add') {
            $f = ['id' => 'fd'.bin2hex(random_bytes(6)), 'label' => $p['type'], 'type' => $p['type'], 'parentId' => isset($p['into']) ? $this->ids[$p['into']] : null, 'required' => false, 'specialSettings' => []];
            array_splice($this->canvas, isset($p['before']) ? $this->at($p['before']) : count($this->canvas), 0, [$f]);
            $this->ids[$p['field']] = $f['id'];

            return [$p['field'] => $f['id']];
        }
        $i = $this->at($p['field']);
        $f = &$this->canvas[$i];
        match ($action) {
            'field.setLabel' => $f['label'] = $p['value'],
            'field.setPlaceholder' => $f['placeholder'] = $p['value'],
            'field.setDescription' => $f['description'] = $p['value'],
            'field.setSpan' => $f['span'] = $p['value'],
            'field.setFormula' => $f['formula'] = $p['formula'],
            'field.setSwitch' => $f[['必填' => 'required', '可见' => 'visible', '只读' => 'readonly'][$p['name']]] = $p['on'],
            'field.setOptions' => $f['specialSettings']['options'] = array_map(static fn ($o) => ['label' => $o], $p['options']),
            'field.setDefaultOption' => $f['specialSettings']['defaultValue'] = $p['value'],
            'field.setSource' => $f['specialSettings'] = ['sourceFormId' => $p['column_id'], 'selectedDisplayFields' => $p['display']] + $f['specialSettings'],
            'field.setFillRules' => $f['specialSettings']['mappingRules'] = array_map(fn ($r) => ['from' => $r['from'], 'to' => $this->ids[$r['to']]], $p['rules']),
            'field.remove' => array_splice($this->canvas, $i, 1),
            'field.select' => null,
            default => throw new \RuntimeException('不认识的动作 '.$action),
        };

        return [];
    }

    private function at(string $code): int
    {
        foreach ($this->canvas as $i => $f) {
            if ($f['id'] === ($this->ids[$code] ?? null)) {
                return $i;
            }
        }
        throw new \RuntimeException('画布上没有 '.$code);
    }

    /** @return array<string, string> */
    private function approval(string $action, array $p): array
    {
        $new = static fn () => 'nd'.bin2hex(random_bytes(6));
        if ($action === 'approval.open') {
            $f = $this->read('approval-flows/current', ['system_id' => $this->app, 'column_id' => $p['column_id']]);
            $this->flow = ['column' => $p['column_id'], 'id' => $f['id'] ?? null, 'nodes' => $f['flow']['nodes'] ?? []];

            return [];
        }
        if ($action === 'approval.verify') {
            $batch = end($this->batches);
            $f = $this->read('approval-flows/current', ['system_id' => $this->app, 'column_id' => $batch['target']['column_id']]);
            $want = array_values($this->ids);
            $have = array_column($f['flow']['nodes'] ?? [], 'id');
            sort($want);
            sort($have);
            if ($want === [] || $have !== $want) {
                throw new \RuntimeException('读回来的审批流和画的不一样：'.json_encode([$want, $f], JSON_UNESCAPED_UNICODE));
            }

            return [];
        }
        $refs = [];
        if ($action === 'approval.add_node') {
            $refs[$p['key']] = $new();
            $this->flow['nodes'][] = ['id' => $refs[$p['key']], 'type' => 'approval', 'name' => $p['name'], 'in' => $this->ids[$p['in'] ?? ''] ?? null];
        } elseif ($action === 'approval.add_condition') {
            foreach ($p['branches'] as $b) {
                $refs[$b['key']] = $new();
                $this->flow['nodes'][] = ['id' => $refs[$b['key']], 'type' => 'branch', 'name' => $b['name'], 'isDefault' => $b['fallback'] ?? false];
            }
        } else {
            $id = $this->ids[$p['node'] ?? $p['branch']];
            foreach ($this->flow['nodes'] as $i => $n) {
                if ($n['id'] === $id) {
                    $this->flow['nodes'][$i]['set'] = $p;
                }
            }
        }
        $this->ids = $refs + $this->ids;

        return $refs;
    }

    // ---------- 保存 ----------

    /** @return array{0: int, 1: array<mixed>, 2: array<string, mixed>} 状态、回包、看到的编号 */
    public function save(array $step, ?string $ticket): array
    {
        $p = (array) $step['params'];
        $app = $this->app;
        switch ($step['action']) {
            case 'tree.addGroup':
            case 'tree.newForm':
                $form = $step['action'] === 'tree.newForm';
                $group = $form && isset($p['group']) ? ($this->groups[$p['group']] ?? throw new \RuntimeException('批里没给分组编号')) : null;
                [$status, $json] = ($this->gateway)('POST', "system-apps/{$app}/columns", $form ? ['node_type' => $p['flow'] ? 'flow_form' : 'form', 'name' => '未命名表单', 'parent_id' => $group] : ['node_type' => 'group', 'name' => $p['name'], 'parent_id' => null], $ticket);
                $seen = ['column_id' => $json['id'] ?? null];
                break;
            case 'form.rename':
                [$status, $json] = ($this->gateway)('PUT', "system-apps/{$app}/columns/{$this->open}/name", ['name' => $p['name']], $ticket);
                $seen = ['column_id' => $this->open];
                $this->title = $p['name'];
                break;
            case 'form.save':
                ($this->gateway)('PUT', "system-apps/{$app}/columns/{$this->open}/name", ['name' => $this->title], $ticket);
                [$status, $json] = ($this->gateway)('POST', 'forms/designer/definitions', $this->definition(), $ticket);
                $seen = ['definition_id' => $json['id'] ?? null];
                break;
            default:
                [$status, $json] = ($this->gateway)('POST', 'approval-flows', ['system_id' => $app, 'column_id' => $this->flow['column'], 'id' => $this->flow['id'], 'flow' => ['nodes' => $this->flow['nodes']]], $ticket);
                $seen = ['flow_id' => $json['id'] ?? null];
        }
        if ($status < 300) {
            $this->landed($step['action'], $seen);
        }

        return [$status, $json, $seen];
    }

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return ['system_id' => $this->app, 'column_id' => $this->open, 'schema' => ['formSchema' => ['title' => $this->title], 'fieldSchema' => $this->canvas]] + ($this->base === null ? [] : ['base_definition_id' => $this->base]);
    }

    /** @var array<string, int> 分组代号 → 栏目编号 */
    public array $groups = [];

    /** @return array<mixed> 页面自己读平台的数据，读不到就停 */
    private function read(string $path, array $query, bool $maybe = false): array
    {
        [$status, $json] = ($this->gateway)('GET', $path, $query, null);
        if ($maybe && $status === 404) {
            return [];
        }
        if ($status >= 400) {
            throw new \RuntimeException("读不到 {$path}：{$status} ".json_encode($json, JSON_UNESCAPED_UNICODE));
        }

        return $json;
    }

    /** @return list<array<string, mixed>> 摊平的栏目 */
    private function columns(): array
    {
        $tree = $this->read("system-apps/{$this->app}/columns/tree", []);
        $out = [];
        foreach ($tree as $c) {
            $out = [...$out, $c, ...($c['children'] ?? [])];
        }

        return $out;
    }

    /** @param array<string, mixed> $ids */
    private function landed(string $action, array $ids): void
    {
        if ($action === 'tree.newForm') {
            [$this->open, $this->base, $this->canvas, $this->title] = [$ids['column_id'], null, [], '未命名表单'];
        } elseif ($action === 'form.save') {
            [$this->open, $this->base, $this->canvas] = [null, null, []];
        }
    }
}
