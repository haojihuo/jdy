<?php
/** 【只读】启用中、但有审批节点没配审批人的流程。只有 SELECT，会话设成只读事务；只输出企业编号、系统-流程编号、数量。 */
[$root] = [getcwd()];
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection((string) config('tenant.mysql_template_connection', 'mysql'));
$db->statement('SET SESSION TRANSACTION READ ONLY');
$prefix = (string) config('tenant.db_prefix', 'company_');
// 判断口径和新版启用检查（approverConfigError）一致
$bad = static function (mixed $a): bool {
    if (! is_array($a)) {
        return true;
    }

    return match ((string) ($a['mode'] ?? '')) {
        'member' => ! is_array($a['members'] ?? null) || $a['members'] === [],
        'memberField' => trim((string) ($a['memberFieldId'] ?? '')) === '',
        'initiator' => false,
        'deptLeader' => (int) ($a['deptLeaderLevel'] ?? 0) <= 0,
        default => true,
    };
};
$walk = static function (array $nodes) use (&$walk, $bad): array {
    $n = [0, 0, 0]; // 没配审批人的节点、其中「找不到人自动通过」的、审批节点总数
    foreach ($nodes as $x) {
        if (! is_array($x)) {
            continue;
        }
        if (($x['type'] ?? '') === 'approval') {
            $n[2]++;
            if ($bad($x['approver'] ?? null)) {
                $n[0]++;
                $p = $x['advanced']['emptyPolicy'] ?? null;
                $p = is_array($p) ? ($p['mode'] ?? $p['type'] ?? '') : $p;
                $n[1] += in_array((string) $p, ['pause', 'toMember', 'to_member'], true) ? 0 : 1;
            }
        }
        foreach ((array) ($x['branches'] ?? []) as $b) {
            foreach ($walk(is_array($b['children'] ?? null) ? $b['children'] : []) as $i => $v) {
                $n[$i] += $v;
            }
        }
    }

    return $n;
};
$total = $empty = $seen = 0;
$rows = [];
foreach ($db->select("SELECT table_schema AS d, table_name AS t FROM information_schema.tables WHERE table_name REGEXP '^(system_[0-9]+_)?approval_flows$' ORDER BY 1, 2") as $r) {
    if (! preg_match('/^'.preg_quote($prefix, '/').'(\d+)/', $r->d, $c)) {
        continue;
    }
    $sys = preg_match('/^system_(\d+)_/', $r->t, $m) ? $m[1] : '0';
    foreach ($db->select('SELECT id, flow_json FROM `'.str_replace('`', '', $r->d).'`.`'.str_replace('`', '', $r->t)."` WHERE status = 'active'") as $f) {
        $total++;
        $nodes = json_decode((string) $f->flow_json, true)['nodes'] ?? null;
        $n = $walk(is_array($nodes) ? $nodes : []);
        if (! is_array($nodes) || $nodes === []) {
            $empty++;
        }
        $seen += $n[2];
        if ($n[0] > 0 || $nodes === [] || $nodes === null) {
            $rows[] = [$c[1], "$sys-{$f->id}", $n[2], $n[0], $n[1]];
        }
    }
}
echo "## 启用中的审批流 {$total} 条，其中有节点没配审批人或没有节点的 ".count($rows)." 条（没有任何节点的 {$empty} 条）；共看了 {$seen} 个审批节点\n";
echo "  企业\t系统-流程\t审批节点\t没配审批人\t其中会自动通过\n";
foreach ($rows as $r) {
    echo '  '.implode("\t", $r)."\n";
}
