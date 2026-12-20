# 员工对照表（双人审核认人全靠它）：只读，每台代码机输出一行，由 r18.sh staff-map 汇总比较。不打印员工编号和姓名
source "$(dirname "$0")/common.sh"; M=$J/run/ops/staff-map.json; O=$J/ops-service; U=$(stat -c %U "$O/storage")
c=$(grep -cE '^[^#].*jdy2-cronwrap\.sh ops-schedule( |$)' $CR/jdy2-ops 2>/dev/null || true)
r=0; ! runuser -u "$U" -- cat "$M" >/dev/null 2>&1 || r=1
cat > "$B/staff-map.php" <<'P'
<?php [, $f, $ip, $cron, $read] = $argv; $n = time(); $j = json_decode((string) @file_get_contents($f), true); $u = is_array($j) ? ($j['users'] ?? null) : null; $o = is_array($j) ? ($j['off'] ?? null) : null;
if (! is_array($u)) { echo "对照表 $ip $n -1 0 - - $cron $read\n"; exit; }
ksort($u); if (is_array($o)) { sort($o); } $at = is_string($j['at'] ?? null) ? (int) strtotime($j['at']) : 0; $mt = (int) filemtime($f);
$pp = is_array($j['people'] ?? null) ? $j['people'] : null; if (is_array($pp)) { ksort($pp); }
echo implode(' ', ['对照表', $ip, $n, $at > $n + 300 ? -2 : $n - min($at, $mt), count($u), is_array($o) ? count($o) : '-', substr(md5(json_encode([$u, $o, $pp])), 0, 12), $cron, $read, is_array($pp) ? count($pp) : '-']), "\n";   // 最后一列：登记了证件的员工数（XF，旧版 ops 写的没有这一项）
P
php "$B/staff-map.php" "$M" "$ME" "$c" "$r"
