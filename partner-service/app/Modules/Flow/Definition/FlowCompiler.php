<?php

namespace App\Modules\Flow\Definition;

use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;

/**
 * 编译（P2 §3.7）：校验通过的画布 → 引擎执行的结构。发布时冻结：表单字段按当时已发布版本内嵌，
 * 之后表单再改也不影响这个流程版本；实例启动时再整份拷进实例（compiled_snapshot）。
 */
final class FlowCompiler
{
    public const DEFAULT_SETTINGS = [
        'withdraw_rule' => 'before_payment', // none | before_first_review | before_payment | any
        'max_visits' => 10,                   // 每节点最多进入次数（可配到 30）
        'max_steps' => 200,                   // 每实例最多节点运行数
        'draft_expire_days' => 30,            // 草稿多少天无操作自动放弃
    ];

    public static function settings(array $s): array
    {
        $out = array_merge(self::DEFAULT_SETTINGS, array_intersect_key($s, self::DEFAULT_SETTINGS));
        $out['max_visits'] = max(1, min(30, (int) $out['max_visits']));
        $out['max_steps'] = max(10, min(500, (int) $out['max_steps']));
        if (! in_array($out['withdraw_rule'], ['none', 'before_first_review', 'before_payment', 'any'], true)) {
            $out['withdraw_rule'] = 'before_payment';
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function compile(string $flowCode, int $version, string $purpose, array $graph, array $settings): array
    {
        $g = Graph::parse($graph);
        $anc = $g->ancestors();
        $nodes = [];
        $refs = ['forms' => [], 'papers' => [], 'trainings' => []];
        foreach ($g->nodes as $id => $n) {
            $type = $n['type'];
            $config = $n['config'];
            if ($type === 'form' && ! empty($config['form_code'])) {
                $q = DB::table('pf_forms')->where('code', (string) $config['form_code'])->where('status', 'published');
                if (! empty($config['form_version'])) {
                    $q->where('version', (int) $config['form_version']);
                }
                $form = $q->orderByDesc('version')->first();
                if ($form !== null) {
                    $config['form_version'] = (int) $form->version;
                    $config['fields'] = J::dec($form->field_schema);
                    $config['form_schema'] = J::dec($form->form_schema);
                    $refs['forms'][$form->code] = (int) $form->version;
                }
            }
            if ($type === 'exam') {
                if (! empty($config['paper_code'])) {
                    $refs['papers'][(string) $config['paper_code']] = true;
                }
                if (! empty($config['training_code'])) {
                    $refs['trainings'][(string) $config['training_code']] = true;
                }
            }
            $outs = $g->outs[$id];
            foreach (NodeTypes::TYPES[$type]['ports'] ?? [] as $p) {
                if (! isset($outs[$p]) && isset(NodeTypes::DEFAULT_OUT[$type.'.'.$p])) {
                    $outs[$p] = NodeTypes::DEFAULT_OUT[$type.'.'.$p];
                }
            }
            $node = ['id' => $id, 'type' => $type, 'name' => $n['name'], 'actor' => NodeTypes::actor($type), 'config' => $config, 'outs' => $outs, 'back' => []];
            foreach ($g->outs[$id] as $port => $_) {
                if ($g->isBack($id, $port)) {
                    $node['back'][] = $port;
                }
            }
            if ($type === 'condition') {
                $node['branches'] = [];
                foreach ((array) ($config['branches'] ?? []) as $b) {
                    $node['branches'][] = ['id' => (string) $b['id'], 'name' => (string) ($b['name'] ?? $b['id']), 'when' => (array) ($b['when'] ?? []), 'to' => $outs[(string) $b['id']] ?? null];
                }
                $node['branches'][] = ['id' => 'default', 'name' => '默认', 'when' => null, 'to' => $outs['default'] ?? null];
            }
            $nodes[$id] = $node;
        }
        $compiled = [
            'flow_code' => $flowCode,
            'version' => $version,
            'purpose' => $purpose,
            'start' => $g->start,
            'settings' => self::settings($settings),
            'nodes' => $nodes,
            'ancestors' => $anc,
            'main_path' => self::mainPath($g),
            'refs' => ['forms' => $refs['forms'], 'papers' => array_keys($refs['papers']), 'trainings' => array_keys($refs['trainings'])],
        ];
        $compiled['checksum'] = hash('sha256', (string) J::enc($compiled));

        return $compiled;
    }

    /**
     * 企业端步骤条用的主路径：从 start 沿「最常规」出口走（next/pass/paid/default），只列需要人办理和结束的节点。
     *
     * @return list<array{id:string, name:string, type:string}>
     */
    private static function mainPath(Graph $g): array
    {
        $path = [];
        $seen = [];
        $cur = $g->start;
        while ($cur !== null && ! isset($seen[$cur]) && count($seen) < 100) {
            $seen[$cur] = true;
            $n = $g->nodes[$cur];
            if (NodeTypes::human($n['type']) || $n['type'] === 'end_pass') {
                $path[] = ['id' => $cur, 'name' => $n['name'], 'type' => $n['type']];
            }
            $next = null;
            foreach (['next', 'pass', 'paid', 'default'] as $p) {
                if (isset($g->outs[$cur][$p]) && ! $g->isBack($cur, $p)) {
                    $next = $g->outs[$cur][$p];
                    break;
                }
            }
            if ($next === null && $n['type'] === 'condition') {
                foreach ($g->outs[$cur] as $p => $to) {
                    if (! $g->isBack($cur, $p)) {
                        $next = $to;
                        break;
                    }
                }
            }
            $cur = $next;
        }

        return $path;
    }
}
