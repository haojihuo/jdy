<?php

/**
 * 正式站只读核查（P4 审批兜底）——【只读】只有 SELECT，连接本身也设成只读事务，写不进任何东西。
 *
 * 查两件事，只输出企业编号、流程编号和数量，不输出单据内容、人名、流程名：
 *   1. 已启用、但条件分支没有照顾到所有情况的审批流；
 *   2. 走不动的审批单：暂停的；或者「进行中」却没有当前节点、也没有任何人的待办（老版本留下的）。
 *
 * 用法（在能连租户库的那台机器上，用平时跑 workflow-service 的用户）：
 *   把本文件和 P4-BranchCoverage.php 放到同一个临时目录，然后
 *   php P4-审批兜底核查.php /opt/jdy2/newcube/services/workflow-service
 * 上线前后都能跑：判断口径取自同目录的 P4-BranchCoverage.php（与这次上线的启用检查是同一份代码）。
 * 流程编号写成「系统编号-流程编号」，因为流程编号在每个系统里各自从 1 开始。
 */
$root = rtrim((string) ($argv[1] ?? ''), '/');
if ($root === '' || ! is_file($root.'/vendor/autoload.php')) {
    fwrite(STDERR, "用法：php {$argv[0]} <workflow-service 目录>\n");
    exit(2);
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! class_exists(App\Jdy2\BranchCoverage::class)) {
    require __DIR__.'/P4-BranchCoverage.php';
}

$db = Illuminate\Support\Facades\DB::connection((string) config('tenant.mysql_template_connection', 'mysql'));
$db->statement('SET SESSION TRANSACTION READ ONLY');
$prefix = (string) config('tenant.db_prefix', 'company_');

/** 条件节点里没有照顾到所有情况的个数（含嵌套） */
$gaps = function (array $nodes) use (&$gaps): int {
    $n = 0;
    foreach ($nodes as $node) {
        if (! is_array($node) || ($node['type'] ?? '') !== 'condition') {
            continue;
        }
        $n += App\Jdy2\BranchCoverage::covered($node) ? 0 : 1;
        foreach ((array) ($node['branches'] ?? []) as $b) {
            $n += $gaps(is_array($b['children'] ?? null) ? $b['children'] : []);
        }
    }

    return $n;
};

$tables = $db->select(
    "SELECT table_schema AS d, table_name AS t FROM information_schema.tables WHERE table_name LIKE 'system\\_%\\_approval\\_%' ORDER BY table_schema, table_name"
);
$has = [];
foreach ($tables as $row) {
    if (preg_match('/^'.preg_quote($prefix, '/').'(\d+)/', $row->d, $c) && preg_match('/^system_(\d+)_approval_(flows|instances|tasks)$/', $row->t, $m)) {
        $has[$row->d][(int) $m[1]][$m[2]] = (int) $c[1];
    }
}

$badFlows = [];
$stuck = [];
$total = 0;
foreach ($has as $schema => $systems) {
    foreach ($systems as $sys => $kinds) {
        $name = static fn (string $kind): string => '`'.str_replace('`', '', $schema)."`.`system_{$sys}_approval_{$kind}`";
        $company = reset($kinds);
        if (isset($kinds['flows'])) {
            foreach ($db->select('SELECT id, flow_json FROM '.$name('flows')." WHERE status = 'active'") as $f) {
                $total++;
                $flow = json_decode((string) $f->flow_json, true);
                if (($n = $gaps(is_array($flow['nodes'] ?? null) ? $flow['nodes'] : [])) > 0) {
                    $badFlows[] = [$company, "{$sys}-{$f->id}", $n];
                }
            }
        }
        if (isset($kinds['instances'], $kinds['tasks'])) {
            $sql = 'SELECT i.flow_version_id AS f, SUM(i.status = \'paused\') AS p, SUM(i.status = \'running\') AS r FROM '.$name('instances').' i'
                ." WHERE i.status = 'paused' OR (i.status = 'running' AND (i.current_node_id IS NULL OR i.current_node_id = '')"
                .' AND NOT EXISTS (SELECT 1 FROM '.$name('tasks')." t WHERE t.instance_id = i.id AND t.task_type IN ('approve', 'resubmit') AND t.status IN ('pending', 'queued')))"
                .' GROUP BY i.flow_version_id';
            foreach ($db->select($sql) as $s) {
                $stuck[] = [$company, "{$sys}-".(int) $s->f, (int) $s->p, (int) $s->r];
            }
        }
    }
}

echo "启用中的审批流共 {$total} 条\n\n";
echo '一、没有照顾到所有情况的启用中审批流：'.count($badFlows)." 条\n";
echo "企业编号\t流程编号\t缺兜底的条件分支数\n";
foreach ($badFlows as $r) {
    echo implode("\t", $r)."\n";
}
echo "\n二、走不动的审批单\n企业编号\t流程编号\t暂停\t进行中但没有当前节点\n";
foreach ($stuck as $r) {
    echo implode("\t", $r)."\n";
}
echo $stuck === [] ? "（没有）\n" : '合计 '.(array_sum(array_column($stuck, 2)) + array_sum(array_column($stuck, 3)))." 张\n";
