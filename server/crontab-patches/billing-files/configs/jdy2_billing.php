<?php
/**
 * jdy2 新增文件（套餐钱包 C 包）：消息中心 crontab 接 billing-service（契约 product/10 §3 crontab_tasks、messages、f_message_push，§5.2 内部接口）。
 *
 * 来源：仓库 server/crontab-patches/billing-files/configs/jdy2_billing.php，由 billing-apply-patches.php 复制到 <crontab>/configs/
 * （nginx 对 /configs 一律 404）。上游代码里对这些函数的调用也是 billing-apply-patches.php 打上的。
 * 连接参数在同目录 jdy2_billing_config.php（部署时生成，含内部口令）；不存在或口令为空 = 没配置：所有检查放行，行为与改造前一致。
 *
 * 和五个 Laravel 服务里 App\Jdy2Billing\* 的规则一致，只是这里没有框架，用 curl + 文件缓存：
 *   - 权益快照缓存 60 秒（runtime/jdy2-billing/ent-<cid>.json）；连不上时 10 秒内不再尝试（熔断）；
 *   - 拒绝时返回 billing 的状态码和 body，由调用处原样输出（契约 §5.1）；
 *   - 记用量（commit）连不上时放行，写进 runtime/jdy2-billing/pending.jsonl，下次 commit 成功后补交（契约 D11）。
 * 函数返回 null = 放行（含 billing 没配置 / 不可用）；返回 ['status' => int, 'body' => array] = 拒绝。
 */

if (!function_exists('jdy2_billing_config')) {

/** @return array */
function jdy2_billing_config()
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $cfg = [
        'url' => 'http://127.0.0.1:9225',
        'token' => '',
        'service_name' => 'crontab',
        'timeout' => 2,
        'connect_timeout' => 1,
        'cache_ttl' => 60,
        'down_seconds' => 10,
        'runtime_dir' => '',
    ];
    $file = __DIR__ . DIRECTORY_SEPARATOR . 'jdy2_billing_config.php';
    if (is_file($file)) {
        $loaded = include $file;
        if (is_array($loaded)) {
            $cfg = array_merge($cfg, $loaded);
        }
    }
    if ($cfg['runtime_dir'] === '') {
        $cfg['runtime_dir'] = dirname(__DIR__) . '/runtime/jdy2-billing';
    }
    return $cfg;
}

/** 取一项配置。测试可以设 $GLOBALS['jdy2_billing_config_override'] 覆盖部分项 */
function jdy2_billing_cfg($key)
{
    if (isset($GLOBALS['jdy2_billing_config_override']) && is_array($GLOBALS['jdy2_billing_config_override'])) {
        $c = array_merge(jdy2_billing_config(), $GLOBALS['jdy2_billing_config_override']);
    } else {
        $c = jdy2_billing_config();
    }
    return isset($c[$key]) ? $c[$key] : null;
}

function jdy2_billing_configured()
{
    return trim((string)jdy2_billing_cfg('token')) !== '' && trim((string)jdy2_billing_cfg('url')) !== '';
}

function jdy2_billing_runtime($name)
{
    $dir = (string)jdy2_billing_cfg('runtime_dir');
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir . '/' . $name;
}

/**
 * 发请求。返回 ['status' => int, 'body' => array]；连不上 / 5xx / 非 JSON 返回 null。
 * 测试可以设 $GLOBALS['jdy2_billing_transport'] = function ($method, $url, array $headers, $payload) { return [status, rawBody] 或 null; }
 */
function jdy2_billing_request($method, $path, $cid, $uid, $payload = null)
{
    if (!jdy2_billing_configured()) {
        return null;
    }
    $down = jdy2_billing_runtime('down');
    if (is_file($down) && (int)@file_get_contents($down) > time()) {
        return null;
    }
    $url = rtrim((string)jdy2_billing_cfg('url'), '/') . '/api/v1/internal/billing' . $path;
    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
        'X-Billing-Internal-Token: ' . jdy2_billing_cfg('token'),
        'X-Company-Id: ' . intval($cid),
        'X-User-Id: ' . max(0, intval($uid)),
        'X-Service-Name: ' . jdy2_billing_cfg('service_name'),
    ];
    $raw = null;
    $status = 0;
    if (isset($GLOBALS['jdy2_billing_transport']) && is_callable($GLOBALS['jdy2_billing_transport'])) {
        $r = call_user_func($GLOBALS['jdy2_billing_transport'], $method, $url, $headers, $payload);
        if (is_array($r)) {
            $status = (int)$r[0];
            $raw = $r[1];
        }
    } elseif (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT_MS => (int)(1000 * (float)jdy2_billing_cfg('timeout')),
            CURLOPT_CONNECTTIMEOUT_MS => (int)(1000 * (float)jdy2_billing_cfg('connect_timeout')),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload === null ? new stdClass() : $payload, JSON_UNESCAPED_UNICODE));
        }
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if ($raw === false) {
            $raw = null;
        }
        curl_close($ch);
    }
    if ($raw === null || $status === 0 || $status >= 500) {
        @file_put_contents($down, (string)(time() + (int)jdy2_billing_cfg('down_seconds')));
        error_log('jdy2_billing: unavailable ' . $path . ' status=' . $status);
        return null;
    }
    $body = json_decode((string)$raw, true);
    if (!is_array($body)) {
        return null;
    }
    return ['status' => $status, 'body' => $body];
}

function jdy2_billing_unwrap(array $body)
{
    return (array_key_exists('data', $body) && array_key_exists('code', $body)) ? $body['data'] : $body;
}

function jdy2_billing_is_denial($status, array $body)
{
    return in_array((int)$status, [402, 403, 409], true)
        && in_array(isset($body['code']) ? (string)$body['code'] : '', ['QUOTA_EXCEEDED', 'INSUFFICIENT_BALANCE', 'FEATURE_NOT_IN_PLAN', 'CONCURRENCY_LIMIT'], true);
}

/** /check 回 200 + allowed=false 时按契约 §5.1 拼拒绝 */
function jdy2_billing_denial_from_check(array $data)
{
    $map = ['QUOTA_EXCEEDED' => 402, 'INSUFFICIENT_BALANCE' => 402, 'FEATURE_NOT_IN_PLAN' => 403, 'FINANCE_FORBIDDEN' => 403, 'CONCURRENCY_LIMIT' => 409];
    $code = isset($data['reason_code']) ? (string)$data['reason_code'] : 'QUOTA_EXCEEDED';
    if (!isset($map[$code])) {
        $code = 'QUOTA_EXCEEDED';
    }
    $msg = isset($data['message']) ? (string)$data['message'] : ($code === 'FEATURE_NOT_IN_PLAN' ? '当前套餐未开通该功能' : '额度不足，请升级套餐或购买资源包');
    unset($data['allowed'], $data['reason_code'], $data['message'], $data['code']);
    return ['status' => $map[$code], 'body' => ['code' => $code, 'message' => $msg, 'data' => $data]];
}

/** 权益快照，缓存 60 秒；拿不到返回 null */
function jdy2_billing_entitlements($cid)
{
    $cid = intval($cid);
    if ($cid <= 0 || !jdy2_billing_configured()) {
        return null;
    }
    $file = jdy2_billing_runtime('ent-' . $cid . '.json');
    $ttl = (int)jdy2_billing_cfg('cache_ttl');
    if ($ttl > 0 && is_file($file) && filemtime($file) > time() - $ttl) {
        $cached = json_decode((string)@file_get_contents($file), true);
        if (is_array($cached)) {
            return $cached;
        }
    }
    $res = jdy2_billing_request('GET', '/entitlements/' . $cid, $cid, 0);
    if ($res === null || $res['status'] !== 200) {
        return null;
    }
    $data = jdy2_billing_unwrap($res['body']);
    if (!is_array($data) || (!isset($data['meters']) && !array_key_exists('exempt', $data))) {
        return null;
    }
    if ($ttl > 0) {
        @file_put_contents($file . '.tmp', json_encode($data, JSON_UNESCAPED_UNICODE));
        @rename($file . '.tmp', $file);
    }
    return $data;
}

function jdy2_billing_unrestricted(array $ent)
{
    return !empty($ent['exempt']) || (array_key_exists('enforce', $ent) && $ent['enforce'] === false);
}

/** 本地超了才问 /check；返回 null 放行，或拒绝 */
function jdy2_billing_ask($cid, $uid, array $payload)
{
    $res = jdy2_billing_request('POST', '/check', $cid, $uid, $payload);
    if ($res === null) {
        return null;
    }
    if (jdy2_billing_is_denial($res['status'], $res['body'])) {
        return $res;
    }
    if ($res['status'] >= 200 && $res['status'] < 300) {
        $data = jdy2_billing_unwrap($res['body']);
        if (is_array($data) && array_key_exists('allowed', $data) && !$data['allowed']) {
            return jdy2_billing_denial_from_check($data);
        }
    }
    return null;
}

/** 存量（STOCK）检查：$current 为当前占用（不含这次） */
function jdy2_billing_stock($cid, $meter, $current, $qty = 1, $uid = 0)
{
    $ent = jdy2_billing_entitlements($cid);
    if ($ent === null || jdy2_billing_unrestricted($ent)) {
        return null;
    }
    $row = isset($ent['meters'][$meter]) && is_array($ent['meters'][$meter]) ? $ent['meters'][$meter] : null;
    if ($row === null || !isset($row['limit']) || !is_numeric($row['limit']) || (isset($row['enforce']) && $row['enforce'] === false)) {
        return null;
    }
    $limit = (int)$row['limit'];
    if ($limit < 0 || $current + $qty <= $limit) {
        return null;
    }
    return jdy2_billing_ask($cid, $uid, ['meter' => $meter, 'qty' => (int)$qty, 'current' => (int)$current]);
}

/** 功能开关检查 */
function jdy2_billing_feature($cid, $feature, $uid = 0)
{
    $ent = jdy2_billing_entitlements($cid);
    if ($ent === null || jdy2_billing_unrestricted($ent)) {
        return null;
    }
    if (!isset($ent['features']) || !is_array($ent['features']) || !array_key_exists($feature, $ent['features'])) {
        return null;
    }
    if ((int)$ent['features'][$feature] === 1) {
        return null;
    }
    return jdy2_billing_ask($cid, $uid, ['meter' => $feature, 'qty' => 1]);
}

/** 非 2xx、又不是 §5.1 拒绝的回包里，值得留着重试的：口令 / 路由 / 限流这类配置或暂时性问题（400 / 409 / 422 重试也没用） */
function jdy2_billing_retryable($status)
{
    return in_array((int)$status, [401, 403, 404, 408, 425, 429], true);
}

function jdy2_billing_push_pending($cid, $uid, array $payload)
{
    $line = json_encode(['at' => time(), 'company_id' => intval($cid), 'user_id' => intval($uid), 'payload' => $payload], JSON_UNESCAPED_UNICODE);
    if ($line === false || @file_put_contents(jdy2_billing_runtime('pending.jsonl'), $line . "\n", FILE_APPEND | LOCK_EX) === false) {
        error_log('jdy2_billing: pending write failed ' . json_encode($payload, JSON_UNESCAPED_UNICODE));
    }
}

/**
 * 月度用量：先记账再做事（strict：额度不足且不能续用时 billing 回 402、不记账；/commit 默认只记不拦）。
 * billing 不让记就返回拒绝；连不上、或口令 / 路由 / 限流类 4xx 放行并记待补账；参数类 4xx 放行、丢掉、记日志。
 * 待补账里存的是不带 strict 的原 payload：那时消息已经发了，补交只记账。
 */
function jdy2_billing_consume($cid, $meter, $qty, $key, $uid = 0, array $extra = [])
{
    $cid = intval($cid);
    $qty = intval($qty);
    if ($cid <= 0 || $qty <= 0 || !jdy2_billing_configured()) {
        return null;
    }
    $payload = array_merge($extra, ['meter' => $meter, 'qty' => $qty, 'idempotency_key' => (string)$key]);
    if (intval($uid) > 0) {
        $payload['user_id'] = intval($uid);
    }
    $res = jdy2_billing_request('POST', '/commit', $cid, $uid, $payload + ['strict' => true]);
    if ($res === null) {
        jdy2_billing_push_pending($cid, $uid, $payload);
        return null;
    }
    if ($res['status'] >= 200 && $res['status'] < 300) {
        jdy2_billing_flush_pending(50);
        return null;
    }
    if (jdy2_billing_is_denial($res['status'], $res['body'])) {
        return $res;
    }
    if (jdy2_billing_retryable($res['status'])) {
        error_log('jdy2_billing: commit deferred status=' . $res['status']);
        jdy2_billing_push_pending($cid, $uid, $payload);
        return null;
    }
    error_log('jdy2_billing: commit rejected status=' . $res['status'] . ' payload=' . json_encode($payload, JSON_UNESCAPED_UNICODE) . ' body=' . json_encode($res['body'], JSON_UNESCAPED_UNICODE));
    return null;
}

/**
 * 即时推送的幂等键：同一次推送的重试只记一次（复核 P2-12，以前用 uniqid，每次重试都重复计费）。
 * 调用方带了 idempotency_key / request_id（请求体）或 Idempotency-Key / X-Request-Id（请求头）就用它；
 * 否则由「任务 + 接收人 + 正文 + 渠道」算出：同一条消息发给同一批人只算一次。
 */
function jdy2_billing_push_key($cid, $taskmessageId, array $adminids, array $req, $message)
{
    $client = '';
    foreach (['idempotency_key', 'request_id'] as $k) {
        if (isset($req[$k]) && is_scalar($req[$k]) && trim((string)$req[$k]) !== '') {
            $client = trim((string)$req[$k]);
            break;
        }
    }
    if ($client === '') {
        foreach (['HTTP_IDEMPOTENCY_KEY', 'HTTP_X_REQUEST_ID'] as $h) {
            if (!empty($_SERVER[$h])) {
                $client = trim((string)$_SERVER[$h]);
                break;
            }
        }
    }
    if ($client !== '' && strlen($client) <= 200) {
        return 'push:' . intval($cid) . ':' . $taskmessageId . ':r:' . sha1($client);
    }
    $ids = array_map('strval', $adminids);
    sort($ids);
    $parts = [];
    foreach (['title', 'sendurl', 'image', 'sendstyle'] as $k) {
        $parts[$k] = isset($req[$k]) ? (is_array($req[$k]) ? implode(',', $req[$k]) : (string)$req[$k]) : '';
    }
    return 'push:' . intval($cid) . ':' . $taskmessageId . ':c:' . sha1(json_encode([$ids, (string)$message, $parts], JSON_UNESCAPED_UNICODE));
}

/**
 * 定时发送的幂等键（复核 P2-12）：
 *   - 表单日期提醒（带 job_id）：一个作业只发一次，键就是作业号，和什么时候跑、重跑几次无关；
 *   - 周期任务（没有 job_id）：每次到点都是一轮新的发送，用这一轮的计划时刻（cron 起跑的那一分钟）区分。
 *     同一轮的重入由上游 Z-124 的防重入挡住；隔了一分钟以后手工重跑会真的再发一遍，按新的一轮计。
 */
function jdy2_billing_cron_key($cid, $taskmessageId, $jobid, $now = null)
{
    if (intval($jobid) > 0) {
        return 'cron:' . intval($cid) . ':' . $taskmessageId . ':job:' . intval($jobid);
    }
    return 'cron:' . intval($cid) . ':' . $taskmessageId . ':' . date('YmdHi', $now === null ? time() : (int)$now);
}

/** 补交待补账（最多 $max 笔）；billing 又连不上、或口令 / 路由 / 限流类 4xx 就停（留着）；参数类 4xx 丢掉并记日志 */
function jdy2_billing_flush_pending($max = 200)
{
    $file = jdy2_billing_runtime('pending.jsonl');
    if (!is_file($file) || (int)@filesize($file) === 0) {
        return 0;
    }
    $fh = @fopen($file, 'c+');
    if ($fh === false) {
        return 0;
    }
    $sent = 0;
    if (flock($fh, LOCK_EX | LOCK_NB)) {
        $lines = array_values(array_filter(explode("\n", (string)stream_get_contents($fh)), function ($l) {
            return trim($l) !== '';
        }));
        $keep = [];
        $stop = false;
        foreach ($lines as $i => $line) {
            if ($stop || $i >= $max) {
                $keep[] = $line;
                continue;
            }
            $row = json_decode($line, true);
            if (!is_array($row) || !isset($row['payload']) || (int)$row['at'] < time() - 30 * 86400) {
                if (is_array($row)) {
                    error_log('jdy2_billing: pending expired ' . $line);
                }
                continue;
            }
            $res = jdy2_billing_request('POST', '/commit', (int)$row['company_id'], (int)$row['user_id'], $row['payload']);
            if ($res === null || (!jdy2_billing_is_denial($res['status'], $res['body']) && jdy2_billing_retryable($res['status']))) {
                $stop = true;
                $keep[] = $line;
                continue;
            }
            if ($res['status'] >= 200 && $res['status'] < 300) {
                $sent++;
            } else {
                error_log('jdy2_billing: pending refused status=' . $res['status'] . ' ' . $line);
            }
        }
        ftruncate($fh, 0);
        rewind($fh);
        if (!empty($keep)) {
            fwrite($fh, implode("\n", $keep) . "\n");
        }
        fflush($fh);
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    return $sent;
}

/**
 * 企业端新建定时消息任务前（Api::actAddcompanymessage）：功能开关 f_message_push + 任务数 crontab_tasks。
 * $companyinfo 是 app\unit\models\Company（已经切到 company_<cid> 库）。
 */
function jdy2_billing_guard_new_task($cid, $companyinfo, $uid = 0)
{
    $denied = jdy2_billing_feature($cid, 'f_message_push', $uid);
    if ($denied !== null) {
        return $denied;
    }
    $ent = jdy2_billing_entitlements($cid);
    if ($ent === null || jdy2_billing_unrestricted($ent)) {
        return null;
    }
    $current = 0;
    try {
        $rows = $companyinfo->gettablebysql("SELECT COUNT(*) AS c FROM taskmessage WHERE isdel = '0'");
        $current = isset($rows[0]['c']) ? (int)$rows[0]['c'] : 0;
    } catch (\Throwable $e) {
        return null; // 数不出来不拦
    }
    return jdy2_billing_stock($cid, 'crontab_tasks', $current, 1, $uid);
}

}
