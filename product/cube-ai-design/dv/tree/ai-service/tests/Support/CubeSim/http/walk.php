<?php

/**
 * 真 HTTP 走查：页面（模拟执行器）→ 真网关 → 真 ai-service（MySQL）→ 假业务服务。用法见 run.sh。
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

// ---------- 布置 ----------
$w = new CubeWorld;
foreach ([[7, 900, '设备系统'], [7, 901, '别人管的系统'], [7, 902, '第二个系统'], [7, 903, '断网系统'], [8, 990, '别的企业的系统']] as [$c, $id, $name]) {
    $w->system($c, $id, $name);
}
$w->user(7, 42, 'admin', [900, 902, 903], true, '小周');
$w->user(7, 43, 'super_admin', [], true, '老板');
$w->user(7, 44, 'admin', [901], true, '小吴');
$w->user(7, 45, 'admin', [900], true, '小郑');
$w->user(7, 46, 'employee', [900], false, '员工');
$w->user(8, 80, 'super_admin', [], true, '外人');
$world($w);
foreach ([42, 44, 45, 46] as $u) {
    $db->prepare('insert into ai_acl_grants (company_id,user_id,role,granted_by,created_at,updated_at) values (7,?,?,43,now(),now())')->execute([$u, 'editor']);
}

// ---------- 一、样例从头到尾 ----------
[$s, $b] = $api(42, 'GET', 'status');
check('状态查询', 200, $s);
$x = $executor(42, 900);
$x->start();
check('样例搭完', 'done', $x->build());
check('四个栏目，字段数 6 / 8 / 4', [4, [6, 8, 4]], $complete(900));
[, $b] = $api(42, 'GET', "runs/{$x->run}");
check('进度 76 步、5 批', ['done', 76, 5], [$b['data']['run']['status'], $b['data']['run']['progress']['steps_done'], $b['data']['run']['progress']['batches_done']]);
check('没有发布、启用、删除', [], [...$world()->writes('publish'), ...$world()->writes('enable'), ...$world()->writes('delete')]);
check('每张表单只存一次', 3, count($world()->writes('definition')));

// ---------- 二、每一种保存都「写成了但没回音」，中途再刷新 ----------
$w = $world();
foreach (['POST system-apps/903/columns', 'POST forms/designer/definitions', 'PUT system-apps/903/columns/*/name', 'POST approval-flows'] as $m) {
    $w->fault($m, 'lost');
}
$world($w);
$y = $executor(42, 903);
$y->start();
$until($y, 'form.save');
$y->reload();
check('丢回音加刷新后仍搭完', 'done', $y->build());
check('没有建重、没有少', [4, [6, 8, 4]], $complete(903));

// ---------- 三、越权：停在第一张表单保存之前，逐条打 ----------
$z = $executor(42, 902);
$z->start();
[$batch, $step] = $until($z, 'form.save');
$lease = ['token' => $z->lease['token'], 'epoch' => $z->lease['epoch']];
$column = $z->open;
$save = ['system_id' => 902, 'column_id' => $column, 'base_definition_id' => $z->base, 'schema' => ['formSchema' => ['title' => 't'], 'fieldSchema' => $z->canvas]];
$code = static fn (array $r) => [$r[0], $r[1]['code'] ?? null];
$before = $print();
$quiet = static function (string $what, array $want, array $r) use (&$before, $print, $code): void {
    check($what, $want, $code($r));
    $now = $print();
    check('  └ 库和业务数据没变', $before, $now);
    $before = $now;
};
$ticketUrl = "runs/{$z->run}/steps/{$step['id']}/ticket";
$quiet('换企业：外企业超管拿别人的搭建编号', [404, 'CUBE_NOT_FOUND'], $api(80, 'POST', "runs/{$z->run}/claim", ['lease' => $lease]));
$quiet('换企业：外企业超管替别人领凭证', [404, 'CUBE_NOT_FOUND'], $api(80, 'POST', $ticketUrl, ['lease' => $lease]));
$quiet('换企业：外企业看别人的系统', [404, 'CUBE_NOT_FOUND'], $api(80, 'GET', 'systems/902'));
$quiet('换企业：自己带企业头冒充', [404, 'CUBE_NOT_FOUND'], $api(80, 'GET', "runs/{$z->run}", [], ['X-Company-Id' => '7', 'X-User-Id' => '42']));
$quiet('换系统：没有那个系统的搭建范围', [403, 'CUBE_FORBIDDEN'], $api(42, 'POST', 'systems/901/lease', ['tab' => 'tab-0123456789abcdef']));
$quiet('换系统：同企业别的管理员来领这次搭建', [403, 'CUBE_FORBIDDEN'], $api(44, 'POST', "runs/{$z->run}/claim", ['lease' => $lease]));
$quiet('没有搭建权限的员工', [403, 'CUBE_FORBIDDEN'], $api(46, 'POST', 'systems/900/lease', ['tab' => 'tab-0123456789abcdef']));
$session = $db->query('select session_id from ai_cube_bindings where system_app_id=900')->fetch()['session_id'] ?? 0;
$quiet('换会话：拿别的系统的会话来开搭', [404, 'CUBE_NOT_FOUND'], $api(42, 'POST', 'systems/902/preview', ['session_id' => (int) $session]));
$quiet('换会话：不存在的会话', [404, 'CUBE_NOT_FOUND'], $api(42, 'POST', 'systems/902/preview', ['session_id' => 99999]));
$quiet('换搭建编号：步骤不是这次搭建的', [422, 'CUBE_STEP_INVALID'], $api(42, 'POST', "runs/{$x->run}/steps/{$step['id']}/ticket", ['lease' => $lease]));
$quiet('伪造执行权', [409, 'CUBE_LEASE_LOST'], $api(42, 'POST', $ticketUrl, ['lease' => ['token' => str_repeat('a', 32), 'epoch' => $lease['epoch']]]));
$H = ['X-System-Id' => '902', 'X-Jdy2-Cube-Actor' => 'ai'];
$quiet('带 AI 标记没有凭证', [403, 'CUBE_TICKET_REQUIRED'], $gw(42, 'POST', 'forms/designer/definitions', $save, $H));
$quiet('编造凭证', [403, 'CUBE_TICKET_INVALID'], $gw(42, 'POST', 'forms/designer/definitions', $save, $H + ['X-Jdy2-Cube-Ticket' => '1.forged']));
foreach (['绕过网关直连领取接口' => ['POST', "/api/v1/ai/cube-build/runs/{$z->run}/claim"], '绕过网关直接核对凭证' => ['POST', '/api/v1/ai/internal/cube/tickets/consume'], '绕过网关直接回报' => ['POST', '/api/v1/ai/internal/cube/tickets/report']] as $what => [$m, $p]) {
    $r = http($m, $AI.$p, ['lease' => $lease], ['X-Company-Id' => '7', 'X-User-Id' => '42']);
    $quiet($what, [403, 'INTERNAL_TOKEN_REQUIRED'], $r);
}
$r = $gw(42, 'POST', 'ai-generator/internal/cube/tickets/consume', ['ticket' => '1.x', 'company_id' => 7, 'user_id' => 42, 'method' => 'POST', 'path' => 'x']);
check('经网关够不到内部接口', true, $r[0] >= 400);
check('  └ 库和业务数据没变', $before, $print());

// 真凭证：先拿去做别的事，再正常用一次，再重放
[, $t] = $api(42, 'POST', $ticketUrl, ['lease' => $lease] + ($z->base === null ? [] : ['base' => $z->base]));
$T = $H + ['X-Jdy2-Cube-Ticket' => $t['data']['ticket']];
$before = $print();
$flowId = array_values($world()->s['flows'])[0]['id'];
$quiet('真凭证去启用审批流', [403, 'CUBE_WRITE_FORBIDDEN'], $gw(42, 'POST', "approval-flows/{$flowId}/enable", ['system_id' => 900], ['X-System-Id' => '900'] + $T));
$quiet('真凭证去删栏目', [403, 'CUBE_WRITE_FORBIDDEN'], $gw(42, 'DELETE', "system-apps/902/columns/{$column}", [], $T));
$quiet('真凭证去发布', [403, 'CUBE_WRITE_FORBIDDEN'], $gw(42, 'PUT', "system-apps/902/columns/{$column}/publish", ['scopes' => [['type' => 'all']]], $T));
$other = $world()->named('设备档案');
$quiet('真凭证存到别的系统的表单', [403, 'CUBE_TICKET_INVALID'], $gw(42, 'POST', 'forms/designer/definitions', ['system_id' => 900, 'column_id' => $other] + $save, ['X-System-Id' => '900'] + $T));
$quiet('同事捡到真凭证', [403, 'CUBE_TICKET_INVALID'], $gw(43, 'POST', 'forms/designer/definitions', $save, $T));
foreach (['approval-flows/../approval-flows/'.$flowId.'/enable', 'approval-flows/'.$flowId.'%2fenable', 'ai-generator/cube-build/%2e%2e/sessions/1/publish'] as $p) {
    $r = $gw(42, 'POST', $p, ['system_id' => 900], ['X-System-Id' => '900'] + $T);
    check('怪路径被拒 '.$p, true, $r[0] >= 400 && $r[0] < 500);
    check('  └ 库和业务数据没变', $before, $print());
}
check('真凭证正常用一次', true, $gw(42, 'POST', 'forms/designer/definitions', $save, $T)[0] < 300);
$before = $print();
// 表单已经是新的一版，先撞上「不是最新」；没有版本可比的重放看下面并发那条
$quiet('重放同一张凭证', [409, 'CUBE_BASE_STALE'], $gw(42, 'POST', 'forms/designer/definitions', $save, $T));

// 回执没交就刷新：要认出已经存过
$z->reload();
check('存完没报就刷新，接着搭完', 'done', $z->build());
check('没有建重', [4, [6, 8, 4]], $complete(902));

// 权限中途收回
$w = $world();
$w->s['users'][42]['designable'] = [900, 903];
$world($w);
$quietNow = $print();
check('搭建范围收回后续不了执行权', [403, 'CUBE_FORBIDDEN'], $code($api(42, 'POST', 'systems/902/lease', ['tab' => 'tab-0123456789abcdef', 'token' => $z->lease['token']])));
check('搭建范围收回后看不了这个系统', [403, 'CUBE_FORBIDDEN'], $code($api(42, 'GET', 'systems/902')));
check('搭建范围收回后带标记也存不进去', 403, $gw(42, 'POST', 'forms/designer/definitions', $save, $T)[0]);
check('  └ 库和业务数据没变', $quietNow, $print());
$w->s['users'][42]['designable'] = [900, 902, 903];
$world($w);

// 同一凭证并发 8 次，只能成一次
$w = $world();
$w->system(7, 904, '并发系统');
$w->s['users'][42]['designable'][] = 904;
$world($w);
$p = $executor(42, 904);
$p->start();
[, $step] = $until($p, 'tree.addGroup');
[, $t] = $api(42, 'POST', "runs/{$p->run}/steps/{$step['id']}/ticket", ['lease' => ['token' => $p->lease['token'], 'epoch' => $p->lease['epoch']]]);
$multi = curl_multi_init();
$hs = [];
for ($i = 0; $i < 8; $i++) {
    $c = curl_init($GW.'/api/v1/system-apps/904/columns');
    curl_setopt_array($c, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_POSTFIELDS => json_encode(['node_type' => 'group', 'name' => $step['params']['name']]),
        CURLOPT_HTTPHEADER => ['Authorization: Bearer u42', 'Content-Type: application/json', 'Accept: application/json', 'X-System-Id: 904', 'X-Jdy2-Cube-Actor: ai', 'X-Jdy2-Cube-Ticket: '.$t['data']['ticket']]]);
    curl_multi_add_handle($multi, $c);
    $hs[] = $c;
}
do {
    curl_multi_exec($multi, $running);
    curl_multi_select($multi, 0.1);
} while ($running > 0);
$codes = array_map(static fn ($c) => (int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $hs);
check('同一凭证并发 8 次只成一次', 1, count(array_filter($codes, static fn ($c) => $c < 300)));
check('只建出一个分组', 1, $complete(904)[0]);

// 人不带标记，什么都不受影响
check('人自己保存表单', true, $gw(42, 'POST', 'forms/designer/definitions', ['system_id' => 902, 'column_id' => $column, 'base_definition_id' => $world()->s['defs'][$column]['id']] + $save, ['X-System-Id' => '902'])[0] < 300);
check('人自己启用审批流', 200, $gw(42, 'POST', "approval-flows/{$flowId}/enable", ['system_id' => 900], ['X-System-Id' => '900'])[0]);

echo "共 ".($good + $bad)." 项，通过 {$good}，失败 {$bad}\n";
exit($bad === 0 ? 0 : 1);
