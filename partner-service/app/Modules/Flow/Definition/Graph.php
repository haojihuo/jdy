<?php

namespace App\Modules\Flow\Definition;

/**
 * 画布图（vue-flow 产出）的解析与图算法。
 *
 * graph_json：
 *   { nodes: [{id, type, name, config:{...}, position?}],
 *     edges: [{id?, source, target, port|sourceHandle, back?}] }
 * condition 的出口 = config.branches[].id 和 'default'；goto 的去向 = config.target。
 *
 * 回边识别：从 start 做 DFS，指向「仍在栈上」节点的边是回边；去掉回边后是 DAG，
 * 回边目标天然是源的祖先（V5 用来校验 goto / 显式标 back 的边 / 审核固定退回目标）。
 */
final class Graph
{
    /** @var array<string, array<string, mixed>> */
    public array $nodes = [];

    /** @var list<array{source:string, target:string, port:string, back:bool}> */
    public array $edges = [];

    /** @var array<string, array<string, string>> node => port => target */
    public array $outs = [];

    /** @var array<string, bool> "src|port" => true */
    public array $backEdges = [];

    public ?string $start = null;

    /** @var list<string> 解析错误 */
    public array $parseErrors = [];

    public static function parse(array $graph): self
    {
        $g = new self;
        foreach ((array) ($graph['nodes'] ?? []) as $n) {
            if (! is_array($n) || ! isset($n['id'], $n['type'])) {
                $g->parseErrors[] = '节点缺少 id 或 type';

                continue;
            }
            $id = (string) $n['id'];
            if (isset($g->nodes[$id])) {
                $g->parseErrors[] = "节点 id 重复：{$id}";

                continue;
            }
            $g->nodes[$id] = ['id' => $id, 'type' => (string) $n['type'], 'name' => (string) ($n['name'] ?? $n['data']['name'] ?? $id), 'config' => (array) ($n['config'] ?? $n['data']['config'] ?? [])];
            $g->outs[$id] = [];
            if ($n['type'] === 'start' && $g->start === null) {
                $g->start = $id;
            }
        }
        foreach ((array) ($graph['edges'] ?? []) as $e) {
            if (! is_array($e)) {
                continue;
            }
            $s = (string) ($e['source'] ?? '');
            $t = (string) ($e['target'] ?? '');
            $port = (string) ($e['port'] ?? $e['sourceHandle'] ?? 'next');
            if ($port === '') {
                $port = 'next';
            }
            if (! isset($g->nodes[$s]) || ! isset($g->nodes[$t])) {
                $g->parseErrors[] = "连线指向不存在的节点：{$s} → {$t}";

                continue;
            }
            if (isset($g->outs[$s][$port])) {
                $g->parseErrors[] = "节点「{$g->nodes[$s]['name']}」的出口 {$port} 连了多条线";

                continue;
            }
            $g->outs[$s][$port] = $t;
            $g->edges[] = ['source' => $s, 'target' => $t, 'port' => $port, 'back' => (bool) ($e['back'] ?? false)];
        }
        // goto：目标写在 config 里，按一条 next 回边处理
        foreach ($g->nodes as $id => $n) {
            if ($n['type'] === 'goto' && ! empty($n['config']['target']) && isset($g->nodes[(string) $n['config']['target']])) {
                $g->outs[$id]['next'] = (string) $n['config']['target'];
                $g->edges[] = ['source' => $id, 'target' => (string) $n['config']['target'], 'port' => 'next', 'back' => true];
            }
        }
        $g->classify();

        return $g;
    }

    /** DFS 标出回边 */
    private function classify(): void
    {
        if ($this->start === null) {
            return;
        }
        $state = []; // 1 = 在栈上, 2 = 完成
        $stack = [[$this->start, array_keys($this->outs[$this->start])]];
        $state[$this->start] = 1;
        while ($stack !== []) {
            $top = &$stack[count($stack) - 1];
            [$node, $ports] = $top;
            if ($ports === []) {
                $state[$node] = 2;
                unset($top);
                array_pop($stack);

                continue;
            }
            $port = array_shift($top[1]);
            unset($top);
            $to = $this->outs[$node][$port];
            if (($state[$to] ?? 0) === 1) {
                $this->backEdges[$node.'|'.$port] = true;
            } elseif (! isset($state[$to])) {
                $state[$to] = 1;
                $stack[] = [$to, array_keys($this->outs[$to])];
            }
        }
    }

    public function isBack(string $src, string $port): bool
    {
        return isset($this->backEdges[$src.'|'.$port]);
    }

    /** 前向（去掉回边）后继 @return list<string> */
    public function forward(string $id): array
    {
        $out = [];
        foreach ($this->outs[$id] ?? [] as $port => $to) {
            if (! $this->isBack($id, $port)) {
                $out[] = $to;
            }
        }

        return array_values(array_unique($out));
    }

    /** 全部后继（含回边） @return list<string> */
    public function succ(string $id): array
    {
        return array_values(array_unique(array_values($this->outs[$id] ?? [])));
    }

    /** 从 $from 出发可达的节点（$skip 里的节点不穿过；$forwardOnly 只走前向边） @return array<string, true> */
    public function reach(string $from, array $skip = [], bool $forwardOnly = false): array
    {
        $seen = [$from => true];
        $q = [$from];
        while ($q !== []) {
            $n = array_shift($q);
            if ($n !== $from && isset($skip[$n])) {
                continue;
            }
            foreach ($forwardOnly ? $this->forward($n) : $this->succ($n) as $m) {
                if (! isset($seen[$m])) {
                    $seen[$m] = true;
                    $q[] = $m;
                }
            }
        }

        return $seen;
    }

    /** 前向 DAG 中每个节点的祖先 @return array<string, list<string>> */
    public function ancestors(): array
    {
        $pred = [];
        foreach ($this->nodes as $id => $_) {
            foreach ($this->forward($id) as $to) {
                $pred[$to][] = $id;
            }
        }
        $out = [];
        foreach ($this->nodes as $id => $_) {
            $seen = [];
            $q = $pred[$id] ?? [];
            while ($q !== []) {
                $p = array_shift($q);
                if (isset($seen[$p])) {
                    continue;
                }
                $seen[$p] = true;
                foreach ($pred[$p] ?? [] as $pp) {
                    $q[] = $pp;
                }
            }
            $out[$id] = array_keys($seen);
        }

        return $out;
    }
}
