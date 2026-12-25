<?php

// 本机替身 007CDN（php -S 路由脚本，只给测试用）。响应外形按 user-api-guide.md；状态和故障注入都在 STUB_DIR 里。
$dir = getenv('STUB_DIR');
$lock = fopen($dir.'/lock', 'c');
flock($lock, LOCK_EX);
$load = static fn (string $f, $d) => is_file("$dir/$f") ? json_decode(file_get_contents("$dir/$f"), true) : $d;
$S = $load('state.json', ['servers' => [], 'certs' => [], 'headers' => [], 'wl' => [], 'n' => 0]);
$now = is_file("$dir/now") ? (int) file_get_contents("$dir/now") : time();
$m = $_SERVER['REQUEST_METHOD'];
$p = substr(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), strlen('/api/v1'));
$raw = file_get_contents('php://input');
$b = json_decode($raw, true);
file_put_contents("$dir/log", json_encode(['m' => $m, 'p' => $p, 'b' => $b, 'q' => $_GET])."\n", FILE_APPEND);
$save = static function () use (&$S, $dir): void {
    file_put_contents("$dir/state.json", json_encode($S));
};
$out = static function (int $status, $body, array $h = []): never {
    http_response_code($status);
    header('Content-Type: application/json');
    header('X-Request-ID: stub-1');
    foreach ($h as $x) {
        header($x);
    }
    echo is_string($body) ? $body : json_encode($body);
    exit;
};
$ok = static function ($data = null) use ($out, $save, &$fault): never {
    $save();
    if ($fault !== null && ! empty($fault['apply'])) {   // 做成了，但回的是失败
        $out($fault['status'], $fault['body'] ?? ['code' => 50000, 'message' => 'boom']);
    }
    $out(200, ['code' => 0, 'message' => 'success', 'data' => $data]);
};
$err = static fn (int $s, int $c, string $msg) => $out($s, ['code' => $c, 'message' => $msg]);

if (($_SERVER['HTTP_X_ACCESS_KEY_ID'] ?? '') !== 'AKIDSTUB12345678' || ($_SERVER['HTTP_X_ACCESS_KEY_SECRET'] ?? '') !== 'SECRETSTUB1234567890abcdef') {
    $err(401, 40100, 'invalid access key '.($_SERVER['HTTP_X_ACCESS_KEY_ID'] ?? '').' secret '.($_SERVER['HTTP_X_ACCESS_KEY_SECRET'] ?? ''));
}
$fault = null;
$F = $load('faults.json', []);
foreach ($F as $i => $f) {
    if ($f['times'] > 0 && preg_match('#^'.$f['match'].'$#', "$m $p") === 1) {
        $F[$i]['times']--;
        file_put_contents("$dir/faults.json", json_encode($F));
        $fault = $f;
        break;
    }
}
if ($fault !== null) {
    if (isset($fault['inject_cert'])) {
        foreach ($S['servers'] as &$x) {
            $x['https'] = ['enabled' => true, 'ports' => [443], 'certificate_ids' => [...$x['https']['certificate_ids'], $fault['inject_cert']]];
        }
        unset($x);
        $save();
    }
    if (isset($fault['sleep'])) {
        flock($lock, LOCK_UN);
        usleep((int) ($fault['sleep'] * 1e6));
    }
    if (empty($fault['apply'])) {
        $out($fault['status'] ?? 200, $fault['body'] ?? ['code' => ($fault['status'] ?? 500) * 100, 'message' => $fault['message'] ?? 'fault'], $fault['headers'] ?? []);
    }
}
$id = static function (string $k) use (&$S): string {
    return $k.'_'.str_pad((string) ++$S['n'], 4, '0', STR_PAD_LEFT);
};
$need = static function (array $keys) use ($b, $err): void {   // 文档：未知字段、null 会被拒
    foreach ((array) $b as $k => $v) {
        if (! in_array($k, $keys, true) || $v === null) {
            $err(400, 40000, 'unknown or null field '.$k);
        }
    }
};
$page = static fn (array $rows): array => ['list' => array_values($rows), 'total' => count($rows)];

if ($p === '/open/user/profile') {
    $ok(['id' => 'u1', 'username' => 'private-name', 'phone' => '13800000000']);
}
if ($p === '/open/user/clusters/available') {
    $ok([['id' => 'clu_1', 'name' => '大陆一区']]);
}
if ($p === '/open/user/packages/my') {
    $ok($page([['id' => 'pkg_1', 'name' => '大陆基础套餐', 'cluster_ids' => ['clu_1'], 'expires_at' => '2027-01-01T00:00:00Z', 'status' => 'active', 'features' => ['ssl', 'waf']]]));
}
if ($p === '/open/user/traffic-packages') {
    $ok($page([['id' => 'tp_1', 'name' => '大陆基础套餐 100G', 'kind' => 'traffic_package', 'status' => 'active'], ['id' => 'tp_old', 'name' => '旧流量包', 'status' => 'expired']]));
}
if ($p === '/open/user/cluster-pricing') {
    $ok([['id' => 'pri_1', 'cluster_id' => 'clu_1']]);
}
if ($p === '/open/user/waf/templates') {
    $ok(['templates' => [['id' => 'waf_1', 'name' => '默认']]]);
}
if ($p === '/open/user/logs/access/ranking') {
    $ok($load('ranking.json', []));
}
if ($p === '/open/user/servers' && $m === 'GET') {
    $k = $_GET['keyword'] ?? '';
    $ok($page(array_map(static fn (array $x): array => ['id' => $x['id'], 'name' => $x['name'], 'full_cname' => $x['cname']], array_filter($S['servers'], static fn (array $x): bool => $k === '' || str_contains($x['name'], $k)))));
}
if ($p === '/open/user/servers' && $m === 'POST') {
    $need(['server', 'domain', 'http_ports', 'https_ports', 'billing_method', 'billing_source_id', 'origin_config']);
    [$b['billing_method'], $b['billing_source_id']] === ['package', 'pkg_1'] || [$b['billing_method'], $b['billing_source_id']] === ['traffic_package', 'tp_1'] || $err(422, 42200, 'billing');
    $i = $id('srv');
    $S['servers'][$i] = ['id' => $i, 'name' => $b['server']['name'], 'cname' => $i.'.cdn-stub.net', 'domains' => [['id' => $id('dom'), 'domain' => $b['domain']]],
        'http' => ['enabled' => true, 'ports' => [80], 'redirect_https' => false], 'https' => ['enabled' => false, 'ports' => [], 'certificate_ids' => []]];
    $S['servers'][$i]['origin'] = ['id' => $id('org')] + $b['origin_config']['origins'][0] + ['host_header' => is_file("$dir/auto_host") ? file_get_contents("$dir/auto_host") : ''];
    $ok(['id' => $i, 'name' => $b['server']['name']]);
}
if ($p === '/open/user/certificates' && $m === 'GET') {
    $k = $_GET['keyword'] ?? '';
    $ok($page(array_filter($S['certs'], static fn (array $c): bool => $k === '' || in_array($k, $c['domain_names'], true))));
}
if ($p === '/open/user/certificates/letsencrypt') {
    $need(['domain_names', 'server_id', 'le_email', 'le_challenge_type', 'auto_renew']);
    $i = $id('crt');
    $S['certs'][$i] = ['id' => $i, 'domain_names' => $b['domain_names'], 'created_at' => gmdate('c', $now), 'ready_at' => $now + (int) $load('cert_delay.json', 0), 'days' => 90];
    $ok(['id' => $i]);
}
if (preg_match('#^/open/user/certificates/([^/]+)(/detail|/renew)?$#', $p, $x)) {
    $i = $x[1];
    isset($S['certs'][$i]) || $err(404, 40400, 'not found');
    $c = &$S['certs'][$i];
    if (($x[2] ?? '') === '/detail') {
        $st = $c['fail'] ?? null;
        $done = $c['ready_at'] <= $now;
        $ok(['id' => $i, 'status' => $st ?? ($done ? 'active' : 'pending'), 'valid_to' => $done ? gmdate('c', $c['ready_at'] + $c['days'] * 86400) : '', 'error_message' => $st !== null ? 'http-01 failed' : '']);
    }
    if (($x[2] ?? '') === '/renew') {
        $c['ready_at'] = $now;
        $c['days'] = 90;
        $ok();
    }
    foreach ($S['servers'] as $s) {
        in_array($i, $s['https']['certificate_ids'], true) && $out(200, ['code' => 409, 'message' => 'certificate in use']);
    }
    unset($c, $S['certs'][$i]);
    $ok();
}
if ($p === '/open/user/domain-whitelist/requests') {
    $m === 'POST' && $S['wl'][] = ['id' => $id('wl'), 'server_id' => $b['server_id'], 'zone_key' => 'xy-telecom', 'zone_name' => '襄阳电信', 'domain' => implode('.', array_slice(explode('.', $b['domains'][0]), -2)), 'domain_mode' => 'root',
        'source_domains_json' => json_encode($b['domains']), 'status' => 'awaiting_confirmation', 'last_error' => '', 'review_note' => ''];
    $ok($page($S['wl']));
}
if (preg_match('#^/open/user/servers/([^/]+)(/.*)?$#', $p, $x) && isset($S['servers'][$x[1]])) {
    $s = &$S['servers'][$x[1]];
    $r = $x[2] ?? '';
    if ($r === '' && $m === 'DELETE') {
        unset($s, $S['servers'][$x[1]]);
        $ok();
    }
    if ($r === '/domains' && $m === 'GET') {
        $ok($s['domains']);
    }
    if ($r === '/domains') {
        $s['domains'][] = ['id' => $id('dom'), 'domain' => $b['domains'][0]];
        $ok();
    }
    if (preg_match('#^/domains/(.+)$#', $r, $y)) {
        count($s['domains']) === 1 && is_file("$dir/keep_last") && $err(400, 40001, 'at least one domain');
        $s['domains'] = array_values(array_filter($s['domains'], static fn (array $d): bool => $d['id'] !== $y[1]));
        $ok();
    }
    if ($r === '/http' || $r === '/https') {
        $k = substr($r, 1);
        if ($m === 'PUT') {
            $need($k === 'http' ? ['enabled', 'ports', 'redirect_https'] : ['enabled', 'ports', 'certificate_ids']);
            is_file("$dir/slow_put") && usleep(20000);
            $s[$k] = $b;
        }
        $ok($s[$k]);
    }
    if ($r === '/origins') {
        $ok([$S['servers'][$x[1]]['origin']]);
    }
    if ($m === 'PUT' && preg_match('#^/origins/(.+)$#', $r, $y)) {
        $need(['address', 'scheme', 'host', 'port', 'host_header', 'weight', 'backup', 'status']);
        $y[1] === $S['servers'][$x[1]]['origin']['id'] || $err(404, 40400, 'not found');
        $S['servers'][$x[1]]['origin'] = ['id' => $y[1]] + $b;
        $ok();
    }
    if ($r === '/headers' && $m === 'GET') {
        $ok(array_values(array_filter($S['headers'], static fn (array $h): bool => $h['server'] === $x[1])));
    }
    if ($r === '/headers') {
        $i = $id('hdr');
        $S['headers'][$i] = ['id' => $i, 'server' => $x[1]] + $b;
        $ok(['id' => $i]);
    }
    if (preg_match('#^/headers/(.+)$#', $r, $y)) {
        isset($S['headers'][$y[1]]) || $err(404, 40400, 'not found');
        if ($m === 'PUT') {
            $S['headers'][$y[1]] = ['id' => $y[1], 'server' => $x[1]] + $b;
        } else {
            unset($S['headers'][$y[1]]);
        }
        $ok();
    }
    if ($r === '/origin-egress') {
        $ok($load('egress.json', ['groups' => [['name' => 'a', 'ips' => ['203.0.114.10', '10.0.0.1', '0.0.0.0/0']], ['ips' => ['203.0.114.11/32']]]]));
    }
    if ($r === '/check-dns') {
        $ok(['matches' => $load('dns_match.json', null), 'recommendation' => 'add cname']);
    }
    if (in_array($r, ['/cc-protection', '/waf/apply-template', '/config/cache', '/cache/purge'], true)) {
        $ok();
    }
}
$err(404, 40400, 'no such route');
