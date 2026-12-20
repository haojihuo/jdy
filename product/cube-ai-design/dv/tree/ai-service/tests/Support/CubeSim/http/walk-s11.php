<?php

/**
 * S11 的真 HTTP 复测（WALK_SCRIPT 指向本文件，用 run.sh 起）：旧代码这里应当一片 FAIL（洞能重现），新代码全部 OK。
 * 每条越权都看两头：回的是不是拒绝，库和业务数据有没有被改。
 */

use Tests\Support\CubeSim\CubeWorld;
use Tests\Support\CubeSim\HeadlessExecutor;
use Tests\Support\CubeSim\SimRefused;

require __DIR__.'/../../../../vendor/autoload.php';

[$GW, $AI, $UP] = [getenv('WALK_GW'), getenv('WALK_AI'), getenv('WALK_UP')];
$db = new PDO('mysql:host=127.0.0.1;dbname='.getenv('DB_DATABASE').';charset=utf8mb4', getenv('DB_USERNAME'), getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$bad = 0;
$good = 0;

function http(string $method, string $url, ?array $body, array $headers): array
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_PATH_AS_IS => true,
        CURLOPT_HTTPHEADER => [...array_map(static fn ($k, $v) => $k.': '.$v, array_keys($headers), $headers), 'Accept: application/json', 'Content-Type: application/json']]);
    if ($body !== null) {
        curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($body === [] ? new stdClass : $body));
    }
    $raw = curl_exec($c);

    return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), json_decode((string) $raw, true) ?? ['raw' => mb_substr((string) $raw, 0, 300)]];
}

function check(string $what, mixed $want, mixed $got): void
{
    global $bad, $good;
    $ok = $want === $got;
    $ok ? $good++ : $bad++;
    echo $ok ? 'OK   ' : 'FAIL ', $what, $ok ? '' : ' 期望 '.json_encode($want, JSON_UNESCAPED_UNICODE).' 实际 '.json_encode($got, JSON_UNESCAPED_UNICODE), "\n";
}

$gw = static function (int $user, string $method, string $path, array $body = [], array $headers = []) use ($GW): array {
    $q = $method === 'GET' && $body !== [] ? '?'.http_build_query($body) : '';

    return http($method, $GW.'/api/v1/'.$path.$q, $method === 'GET' ? null : $body, $headers + ['Authorization' => 'Bearer u'.$user]);
};
$api = static fn (int $user, string $method, string $path, array $body = [], array $headers = []) => $gw($user, $method, 'ai-generator/cube-build/'.$path, $body, $headers);
$world = static function (?CubeWorld $w = null) use ($UP): CubeWorld {
    $out = new CubeWorld;
    $out->s = http('POST', $UP.'/_world', $w === null ? [] : ['s' => $w->s], [])[1];

    return $out;
};
$executor = static fn (int $user, int $app) => new HeadlessExecutor(
    static fn (string $m, string $p, array $b) => $api($user, $m, $p, $b),
    static fn (string $m, string $p, array $b, ?string $ticket) => $gw($user, $m, $p, $b, ['X-System-Id' => (string) $app, 'X-Jdy2-Cube-Actor' => 'ai'] + ($ticket === null ? [] : ['X-Jdy2-Cube-Ticket' => $ticket])),
    $app,
);
/** 整个库（搭建的表）加业务数据的指纹 */

/** 整个库（搭建的表）加业务数据的指纹 */
$print = static function () use ($db, $world): string {
    $all = [];
    foreach (['systems', 'bindings', 'runs', 'batches', 'steps', 'objects', 'tickets', 'events'] as $t) {
        $all[$t] = $db->query('select * from ai_cube_'.$t.' order by id')->fetchAll();
    }

    return md5(json_encode([$all, $world()->s]));
};
$until = static function (HeadlessExecutor $x, string $action): array {
    $at = [];
    $x->before = static function (array $b, array $s, HeadlessExecutor $me) use ($action, &$at): ?string {
        if ($s['action'] !== $action) {
            return null;
        }
        $me->flush();
        $at = [$b, $s];

        return 'halt';
    };
    $x->build();
    [$x->before, $x->halted] = [null, null];

    return $at;
};
$complete = static function (int $app) use ($world): array {
    $w = $world();
    $cols = array_filter($w->s['columns'], static fn ($c) => $c['app'] === $app);

    return [count($cols), array_map(static fn ($c) => count($w->fields($c['id'])), array_values(array_filter($cols, static fn ($c) => $c['node_type'] !== 'group')))];
};

// ---------- 布置：和 walk.php 一样的人 ----------
$w = new CubeWorld;
foreach ([[7, 900, '设备系统'], [7, 901, '别人管的系统'], [7, 902, '第二个系统'], [7, 903, '第三个系统'], [7, 904, '老板的系统'], [7, 905, '第五个系统'], [7, 906, '第六个系统'], [7, 907, '要删的系统']] as [$c, $id, $name]) {
    $w->system($c, $id, $name);
}
$w->user(7, 42, 'admin', [900, 902], true, '小周');
$w->user(7, 43, 'super_admin', [], true, '老板');
$w->user(7, 44, 'admin', [901], true, '小吴');
$w->user(7, 45, 'admin', [900, 902, 904, 905], true, '小郑');
$w->user(7, 46, 'employee', [900, 904], false, '员工');
$w->user(7, 47, 'admin', [903], true, '小钱');
$w->user(7, 48, 'admin', [906], true, '小孙');
$world($w);
foreach ([42, 44, 45, 46, 47, 48] as $u) {
    $db->prepare('insert into ai_acl_grants (company_id,user_id,role,granted_by,created_at,updated_at) values (7,?,?,43,now(),now())')->execute([$u, 'editor']);
}
$sess = static function () use ($db): string {
    return md5(json_encode([$db->query('select id,user_id,system_name,deleted_at,phase,status,updated_at from ai_gen_sessions order by id')->fetchAll(),
        $db->query('select count(*) n from ai_gen_messages')->fetchAll(), $db->query('select id,status,speed from ai_cube_runs order by id')->fetchAll()]));
};

// 小周（42）开始用 AI 搭 900，搭到第一张表单保存前停住
$x = $executor(42, 900);
$x->start();
$until($x, 'form.save');
$S = (int) $db->query('select session_id from ai_cube_bindings where system_app_id = 900')->fetchColumn();
check('布置：900 已绑定会话、正在搭', [true, 'running'], [$S > 0, $db->query("select status from ai_cube_runs where id = {$x->run}")->fetchColumn()]);

// ---------- S11-1 只管 901 的小吴（44）绕到旧会话接口 ----------
$old = static fn (int $u, string $m, string $p, array $b = []) => $gw($u, $m, 'ai-generator/'.$p, $b);
$ids = static fn (int $u) => array_map(static fn ($r) => (int) $r['id'], $old($u, 'GET', 'sessions', ['mode' => 'studio'])[1]['data'] ?? []);
check('S11-1 看：44 的会话列表里没有 900 的会话', false, in_array($S, $ids(44), true));
check('S11-1 看：本人 42 列表里有', true, in_array($S, $ids(42), true));
check('S11-1 看：超管 43 列表里有', true, in_array($S, $ids(43), true));
$before = $sess();
foreach ([['GET', "sessions/{$S}"], ['GET', "sessions/{$S}/messages"], ['GET', "sessions/{$S}/fields"], ['GET', "sessions/{$S}/outline"], ['GET', "sessions/{$S}/artifacts"],
    ['POST', "sessions/{$S}/modify", ['instruction' => '加一张保养记录，关联设备档案']], ['PUT', "sessions/{$S}/name", ['name' => 'S11注入']],
    ['POST', "sessions/{$S}/pipeline/stop"], ['POST', "sessions/{$S}/chat", ['message' => '加一张表']], ['DELETE', "sessions/{$S}"]] as $c) {
    $r = $old(44, $c[0], $c[1], $c[2] ?? []);
    check("S11-1 44 {$c[0]} {$c[1]} 被拒", [403, 'CUBE_FORBIDDEN'], [$r[0], $r[1]['code'] ?? null]);
}
check('S11-1 44 的请求没改库', $before, $sess());

// 同范围的小郑（45）：能看，不能改、停、删
check('S11-1 45 能看', 200, $old(45, 'GET', "sessions/{$S}")[0]);
foreach ([['PUT', "sessions/{$S}/name", ['name' => '同事改名']], ['POST', "sessions/{$S}/pipeline/stop"], ['DELETE', "sessions/{$S}"]] as $c) {
    $r = $old(45, $c[0], $c[1], $c[2] ?? []);
    check("S11-1 45 {$c[0]} {$c[1]} 被拒", [403, 'CUBE_FORBIDDEN'], [$r[0], $r[1]['code'] ?? null]);
}
check('S11-1 45 的请求没改库', $before, $sess());
check('S11-1 本人 42 照常改名', 200, $old(42, 'PUT', "sessions/{$S}/name", ['name' => '设备系统'])[0]);
check('S11-1 超管 43 照常查看', 200, $old(43, 'GET', "sessions/{$S}")[0]);

// ---------- 复测 2、复测 1：超管 43 绑了 904（没在搭），同范围的 45、员工 46、只管 901 的 44 ----------
$S4 = (int) ($api(43, 'POST', 'systems/904/open')[1]['data']['session_id'] ?? 0);
check('布置：904 绑定了超管的会话', true, $S4 > 0);
$db->exec("update ai_gen_sessions set system_name = '老板系统机密' where id = {$S4}");
$db->exec("insert into ai_usage_ledger (company_id,user_id,period,scene,ref_type,ref_id,model,total_tokens,points,created_at) values (7,43,date_format(now(),'%Y-%m'),'other','gen_session',{$S4},'x',10,1,now())");
$led = static fn (int $u) => $old($u, 'GET', 'quota/ledger');
$row = static fn (array $r) => array_values(array_filter($r[1]['data'] ?? [], static fn ($i) => ($i['ref_type'] ?? '') === 'gen_session'))[0] ?? null;
foreach ([46, 44] as $u) {
    $r = $led($u);
    $one = $row($r);
    check("复测2 {$u} 看不到标题和编号，点数照列", [200, true, null, null, 1.0, false], [$r[0], $one !== null, $one['ref_id'] ?? null, $one['title'] ?? null, (float) ($one['points'] ?? 0), str_contains(json_encode($r[1], JSON_UNESCAPED_UNICODE), '机密')]);
}
check('复测2 超管能看到', [$S4, '老板系统机密'], [$row($led(43))['ref_id'] ?? null, $row($led(43))['title'] ?? null]);

$r = $api(45, 'POST', 'systems/904/unbind', ['session_id' => $S4]);
check('复测1 45 解绑超管的会话被拒', [403, 'CUBE_FORBIDDEN'], [$r[0], $r[1]['code'] ?? null]);
check('复测1 绑定还在', 1, (int) $db->query("select count(*) from ai_cube_bindings where session_id = {$S4}")->fetchColumn());
check('复测1 员工 46 仍读不了字段', 403, $old(46, 'GET', "sessions/{$S4}/fields")[0]);
check('复测1 46 仍改不了名', 403, $old(46, 'PUT', "sessions/{$S4}/name", ['name' => '员工改名'])[0]);
check('复测1 44 仍读不了大纲', 403, $old(44, 'GET', "sessions/{$S4}/outline")[0]);

// ---------- S11-2 同范围的 45 改 42 的速度 ----------
$r = $api(45, 'POST', "runs/{$x->run}/speed", ['speed' => 'slow']);
check('S11-2 45 改速度被拒', [403, 'CUBE_FORBIDDEN'], [$r[0], $r[1]['code'] ?? null]);
check('S11-2 速度没变', 'fast', $db->query("select speed from ai_cube_runs where id = {$x->run}")->fetchColumn());
check('S11-2 本人能改', 200, $api(42, 'POST', "runs/{$x->run}/speed", ['speed' => 'normal'])[0]);

// ---------- S11-6 42 把 45 还没用的会话绑到 902 ----------
$db->exec("insert into ai_gen_sessions (company_id,user_id,intent_text,mode,stage,status,created_at,updated_at) values (7,45,'','studio','intent','active',now(),now())");
$theirs = (int) $db->lastInsertId();
$r = $api(42, 'POST', 'systems/902/open', ['session_id' => $theirs]);
check('S11-6 不能绑同事的会话', [404, 'CUBE_NOT_FOUND'], [$r[0], $r[1]['code'] ?? null]);
check('S11-6 没绑上', 0, (int) $db->query("select count(*) from ai_cube_bindings where session_id = {$theirs}")->fetchColumn());

// ---------- S11-4 只关网关的开关 ----------
$off = static fn (int $u, string $m, string $p, array $b = []) => http($m, getenv('WALK_GW_OFF').'/api/v1/ai-generator/cube-build/'.$p.($m === 'GET' && $b !== [] ? '?'.http_build_query($b) : ''), $m === 'GET' ? null : $b, ['Authorization' => 'Bearer u'.$u]);
$before = $print();
[$s, $b] = $off(43, 'GET', 'status');
check('S11-4 状态说没开放', [200, false], [$s, $b['data']['enabled'] ?? null]);
foreach ([['GET', 'systems/902'], ['POST', 'systems/902/open'], ['POST', 'systems/902/lease', ['tab' => 'tab-0123456789abcdef']], ['POST', 'runs', ['system_app_id' => 902, 'session_id' => $theirs, 'client_id' => 'client-s11-0001']]] as $c) {
    $r = $off(43, $c[0], $c[1], $c[2] ?? []);
    check("S11-4 网关关着 {$c[0]} {$c[1]} 不可用", [404, 'CUBE_DISABLED'], [$r[0], $r[1]['code'] ?? null]);
}
check('S11-4 什么都没建', $before, $print());

// ---------- S11-3 补：授权行在库里被删（不走名单页），下一次请求就停 ----------
$y = $executor(45, 905);
$y->start();
$db->exec('delete from ai_acl_grants where user_id = 45');
$r = $api(45, 'POST', "runs/{$y->run}/claim", ['lease' => $y->lease]);
check('S11-3 库里删授权后请求被拒', 403, $r[0]);
check('S11-3 45 的搭建已停', 'stopped', $db->query("select status from ai_cube_runs where id = {$y->run}")->fetchColumn());

// ---------- S11-3 补：离开企业（请求到不了），靠巡查停 ----------
$z = $executor(47, 903);
$z->start();
$w = $world();
unset($w->s['users'][47]);
$world($w);
$db->exec('update ai_cube_systems set lease_expires_at = date_sub(now(), interval 10 minute) where system_app_id = 903');
exec('cd '.escapeshellarg(getenv('WALK_AI_DIR')).' && DB_CONNECTION=mysql php artisan ai:cube-prune --sweep 2>&1', $out, $rc);
check('S11-3 巡查命令跑完', 0, $rc);
check('S11-3 离开企业的 47 的搭建被巡查停下', 'stopped', $db->query("select status from ai_cube_runs where id = {$z->run}")->fetchColumn());

// ---------- S11-7：账号停用（请求到不了），靠巡查停 ----------
$v = $executor(48, 906);
$v->start();
$w = $world();
$w->s['users'][48]['status'] = 'frozen';
$world($w);
$db->exec('update ai_cube_systems set lease_expires_at = date_sub(now(), interval 7 minute) where system_app_id = 906');
$out = [];
exec('cd '.escapeshellarg(getenv('WALK_AI_DIR')).' && DB_CONNECTION=mysql php artisan ai:cube-prune --sweep 2>&1', $out, $rc);
check('S11-7 停用的 48 的搭建被巡查停下', 'stopped', $db->query("select status from ai_cube_runs where id = {$v->run}")->fetchColumn());
check('S11-7 权限还在的 42 不受影响', true, in_array($db->query("select status from ai_cube_runs where id = {$x->run}")->fetchColumn(), ['planning', 'running', 'paused'], true));

// ---------- 第三轮：删会话连带解绑；系统删了超管也能解；清理删掉会话已删的绑定 ----------
$S7 = (int) ($api(43, 'POST', 'systems/907/open')[1]['data']['session_id'] ?? 0);
check('第三轮 删会话连带解绑', [200, 0], [$old(43, 'DELETE', "sessions/{$S7}")[0], (int) $db->query("select count(*) from ai_cube_bindings where session_id = {$S7}")->fetchColumn()]);
$S7 = (int) ($api(43, 'POST', 'systems/907/open')[1]['data']['session_id'] ?? 0);
$w = $world();
unset($w->s['systems'][907]);
$world($w);
check('第三轮 系统删了，同事 45 解不了', 403, $api(45, 'POST', 'systems/907/unbind', ['session_id' => $S7])[0]);
check('第三轮 系统删了，超管能解', [200, 0], [$api(43, 'POST', 'systems/907/unbind', ['session_id' => $S7])[0], (int) $db->query("select count(*) from ai_cube_bindings where session_id = {$S7}")->fetchColumn()]);

// ---------- S11-3 超管收回 42 的 AI 权限 ----------
$r = $old(43, 'PUT', 'acl/grants', ['grants' => [['user_id' => 44, 'role' => 'editor'], ['user_id' => 45, 'role' => 'editor'], ['user_id' => 46, 'role' => 'editor']]]);
check('S11-3 收回成功', 200, $r[0]);
check('S11-3 42 的搭建自动停下', ['stopped', true], [$db->query("select status from ai_cube_runs where id = {$x->run}")->fetchColumn(), $db->query("select finished_at from ai_cube_runs where id = {$x->run}")->fetchColumn() !== null]);
$r = $api(42, 'POST', "runs/{$x->run}/claim", ['lease' => $x->lease]);
check('S11-3 之后 42 什么都做不了', 403, $r[0]);

echo "共 ".($good + $bad)." 项，通过 {$good}，失败 {$bad}\n";
exit($bad === 0 ? 0 : 1);
