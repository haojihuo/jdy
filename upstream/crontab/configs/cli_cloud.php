<?php
/**
 * CLI 调云（刷新企业收件人）。不依赖 H2O。
 * Token：环境变量 CRONTAB_CLOUD_TOKEN，或 runtime/cloudauth/{cid}.token（企业端 API 请求时写入，不落业务库）。
 */

function crontab_join_ids($ids)
{
    $list = [];
    foreach ((array)$ids as $id) {
        $id = trim((string)$id);
        if ($id !== '') {
            $list[] = $id;
        }
    }
    return implode(',', $list);
}

function crontab_cloud_auth($cid = 0)
{
    $env = getenv('CRONTAB_CLOUD_TOKEN');
    if ($env !== false && trim((string)$env) !== '') {
        $auth = trim((string)$env);
        return (stripos($auth, 'Bearer ') === 0) ? $auth : ('Bearer ' . $auth);
    }
    $cid = intval($cid);
    if ($cid > 0) {
        $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'runtime' . DIRECTORY_SEPARATOR . 'cloudauth' . DIRECTORY_SEPARATOR . $cid . '.token';
        if (is_file($file)) {
            $auth = trim((string)@file_get_contents($file));
            if ($auth !== '') {
                return (stripos($auth, 'Bearer ') === 0) ? $auth : ('Bearer ' . $auth);
            }
        }
    }
    return '';
}

function crontab_cloud_headers($authorization = '', $companyId = '', $extra = [], $jsonBody = false)
{
    $headers = ['Accept: application/json'];
    if ($jsonBody) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($authorization !== '') {
        $headers[] = 'Authorization: ' . $authorization;
    }
    if ($companyId !== '' && $companyId !== null) {
        $headers[] = 'X-Company-Id: ' . $companyId;
    }
    foreach ((array)$extra as $k => $v) {
        if ($v === '' || $v === null) {
            continue;
        }
        if (is_int($k)) {
            $headers[] = (string)$v;
        } else {
            $headers[] = $k . ': ' . $v;
        }
    }
    return $headers;
}

function crontab_cloud_curlget($url, $authorization = '', $companyId = '', $extraHeaders = [])
{
    $result = ['code' => 1, 'data' => []];
    $headers = crontab_cloud_headers($authorization, $companyId, $extraHeaders, false);
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $response = curl_exec($ch);
    if ($response === false) {
        $result = ['code' => -1, 'data' => curl_error($ch)];
    } else {
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($httpCode >= 200 && $httpCode < 300) {
            $result = ['code' => 1, 'data' => json_decode($response, true)];
        } else {
            $result = ['code' => $httpCode, 'data' => $response];
        }
    }
    curl_close($ch);
    return $result;
}

function crontab_cloud_curlpost($url, $authorization = '', $companyId = '', $body = null, $extraHeaders = [])
{
    $result = ['code' => 1, 'data' => []];
    $headers = crontab_cloud_headers($authorization, $companyId, $extraHeaders, true);
    $ch = curl_init();
    $postFields = $body === null ? '{}' : (is_string($body) ? $body : json_encode($body, JSON_UNESCAPED_UNICODE));
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $postFields,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $response = curl_exec($ch);
    if ($response === false) {
        $result = ['code' => -1, 'data' => curl_error($ch)];
    } else {
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($httpCode >= 200 && $httpCode < 300) {
            $result = ['code' => 1, 'data' => json_decode($response, true)];
        } else {
            $result = ['code' => $httpCode, 'data' => $response];
        }
    }
    curl_close($ch);
    return $result;
}

/**
 * 翻页取全列表并核对完整性。
 * 调云接口每页条数由服务端决定（如 platform/customers 忽略 page_size，固定 limit=20），
 * 所以按响应里的 total 和实际每页条数一直翻到取满或空页为止，不能按请求的 page_size 推算页数。
 * @return array{ok: bool, items: array, total: int|null, pages: int, error: string}
 */
function crontab_cloud_list_all($baseUrl, $authorization = '', $companyId = '', $extraQuery = [])
{
    $items = [];
    $total = null;
    $extraQuery = is_array($extraQuery) ? $extraQuery : [];
    $sep = (strpos($baseUrl, '?') !== false) ? '&' : '?';
    for ($page = 1; $page <= 500; $page++) {
        $q = array_merge($extraQuery, ['page' => $page, 'page_size' => 100, 'limit' => 100]);
        $info = crontab_cloud_curlget($baseUrl . $sep . http_build_query($q), $authorization, $companyId);
        if ($info['code'] != 1 || !is_array($info['data'])) {
            return ['ok' => false, 'items' => $items, 'total' => $total, 'pages' => $page - 1, 'error' => 'http_' . $info['code']];
        }
        $data = $info['data'];
        if (isset($data['data']) && is_array($data['data'])) {
            $data = $data['data'];
        }
        if (!isset($data['items']) || !is_array($data['items'])) {
            return ['ok' => false, 'items' => $items, 'total' => $total, 'pages' => $page - 1, 'error' => 'bad_response'];
        }
        foreach ([['total'], ['pagination', 'total'], ['meta', 'total']] as $path) {
            $v = $data;
            foreach ($path as $k) {
                $v = (is_array($v) && isset($v[$k])) ? $v[$k] : null;
            }
            if (is_numeric($v)) {
                $total = intval($v);
                break;
            }
        }
        $pageItems = $data['items'];
        foreach ($pageItems as $v) {
            $items[] = $v;
        }
        if (empty($pageItems)) {
            break;
        }
        if ($total !== null && count($items) >= $total) {
            break;
        }
        if ($total === null) {
            $lastPage = isset($data['total_page']) ? intval($data['total_page']) : (isset($data['pages']) ? intval($data['pages']) : 0);
            $perPage = 0;
            foreach (['limit', 'page_size', 'per_page'] as $k) {
                if (isset($data[$k]) && intval($data[$k]) > 0) {
                    $perPage = intval($data[$k]);
                    break;
                }
            }
            if (($lastPage > 0 && $page >= $lastPage) || ($lastPage === 0 && ($perPage === 0 || count($pageItems) < $perPage))) {
                break;
            }
        }
    }
    if ($total !== null && count($items) < $total) {
        return ['ok' => false, 'items' => $items, 'total' => $total, 'pages' => $page, 'error' => 'incomplete'];
    }
    return ['ok' => true, 'items' => $items, 'total' => $total, 'pages' => $page, 'error' => ''];
}

function crontab_cloud_getpageall($baseUrl, $authorization = '', $companyId = '', $extraQuery = [])
{
    $res = crontab_cloud_list_all($baseUrl, $authorization, $companyId, $extraQuery);
    return $res['items'];
}

/**
 * 当前全部客户企业 ID（与平台「客户管理」同一接口 GET /api/v1/platform/customers，不加筛选）。
 * 取不全时 ok=false，调用方不得把部分名单当作「全部企业」。
 * @return array{ok: bool, ids: int[], total: int|null, error: string}
 */
function crontab_cloud_all_customer_ids($authorization = '')
{
    if ($authorization === '') {
        return ['ok' => false, 'ids' => [], 'total' => null, 'error' => 'auth_missing'];
    }
    $res = crontab_cloud_list_all('http://127.0.0.1:8081/api/v1/platform/customers', $authorization);
    $ids = [];
    foreach ($res['items'] as $customer) {
        $id = (is_array($customer) && isset($customer['company_id'])) ? intval($customer['company_id']) : 0;
        if ($id > 0 && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    if ($res['ok'] && empty($ids)) {
        return ['ok' => false, 'ids' => [], 'total' => $res['total'], 'error' => 'customer_list_empty'];
    }
    return ['ok' => $res['ok'], 'ids' => $ids, 'total' => $res['total'], 'error' => $res['ok'] ? '' : 'customer_list_' . $res['error']];
}

function crontab_platform_role_match($role, $level)
{
    $role = trim((string)$role);
    $level = trim((string)$level);
    if ($role === 'all_staff') {
        return true;
    }
    if ($role === 'super_admin_and_admin') {
        return $level === 'super_admin' || $level === 'admin';
    }
    if ($role === 'super_admin_only') {
        return $level === 'super_admin';
    }
    return false;
}

function crontab_platform_task_has_rule(array $task)
{
    $role = isset($task['sendman']) ? trim((string)$task['sendman']) : '';
    return in_array($role, ['all_staff', 'super_admin_and_admin', 'super_admin_only'], true);
}

/**
 * 平台任务的目标企业：全部企业时每次按当前完整客户目录，否则取 sendcompanyids。
 * 全部企业取不到完整目录时返回 error，调用方不得按部分名单发送。
 * @return array{ids: int[], error: string, total: int|null}
 */
function crontab_platform_scope_company_ids(array $task, $authorization = '')
{
    $ids = [];
    foreach (explode(',', isset($task['sendcompanyids']) ? (string)$task['sendcompanyids'] : '') as $id) {
        $id = intval(trim($id));
        if ($id > 0 && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    $scope = isset($task['sendcompany']) ? trim((string)$task['sendcompany']) : '';
    if ($scope !== 'all' && $scope !== '全部企业') {
        return ['ids' => $ids, 'error' => '', 'total' => null];
    }
    $auths = [(string)$authorization, crontab_cloud_auth(0)];
    foreach ($ids as $id) {
        $auths[] = crontab_cloud_auth($id);
    }
    $last = ['ok' => false, 'ids' => [], 'total' => null, 'error' => 'auth_missing'];
    foreach (array_values(array_unique(array_filter($auths, 'strlen'))) as $auth) {
        $last = crontab_cloud_all_customer_ids($auth);
        if ($last['ok']) {
            return ['ids' => $last['ids'], 'error' => '', 'total' => $last['total']];
        }
    }
    $error = $last['error'] === 'auth_missing' ? 'customer_list_auth_missing' : $last['error'];
    return ['ids' => [], 'error' => $error, 'total' => $last['total']];
}

function crontab_cloud_accounts_page($companyId, $auth, $page = 0, $pageSize = 0)
{
    $url = 'http://127.0.0.1:8081/api/v1/platform/customers/' . intval($companyId) . '/accounts';
    if ($page > 0) {
        $url .= '?' . http_build_query(['page' => $page, 'page_size' => $pageSize, 'limit' => $pageSize]);
    }
    $info = crontab_cloud_curlget($url, $auth);
    if ($info['code'] != 1 || !is_array($info['data'])) {
        return ['ok' => false, 'error' => 'accounts_http_' . $info['code']];
    }
    $data = $info['data'];
    if (isset($data['data']) && is_array($data['data'])) {
        $data = $data['data'];
    }
    if (!isset($data['items']) || !is_array($data['items'])) {
        return ['ok' => false, 'error' => 'accounts_bad_response'];
    }
    $total = null;
    foreach ([['total'], ['pagination', 'total'], ['meta', 'total']] as $path) {
        $v = $data;
        foreach ($path as $k) {
            $v = (is_array($v) && isset($v[$k])) ? $v[$k] : null;
        }
        if (is_numeric($v)) {
            $total = intval($v);
            break;
        }
    }
    return ['ok' => true, 'items' => $data['items'], 'total' => $total];
}

/**
 * 企业账号名册（customers/{id}/accounts）。依次尝试多个令牌。
 * 名册不可信时不当作「该企业无人」：
 * http_error 请求失败；empty 返回成功但没有任何账号（客户企业至少有创建人）；incomplete 条数少于 total 且翻页补不齐。
 * @return array{ok: bool, status: string, items: array, error: string, total: int|null}
 */
function crontab_cloud_company_accounts($companyId, array $auths)
{
    $error = 'auth_missing';
    foreach ($auths as $auth) {
        if ($auth === '') {
            continue;
        }
        $first = crontab_cloud_accounts_page($companyId, $auth);
        if (!$first['ok']) {
            $error = $first['error'];
            continue;
        }
        $items = [];
        $seen = [];
        $append = function (array $rows) use (&$items, &$seen) {
            foreach ($rows as $row) {
                $uid = (is_array($row) && isset($row['user_id'])) ? (string)$row['user_id'] : '';
                $key = $uid !== '' ? $uid : ('#' . count($items));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $items[] = $row;
            }
        };
        $append($first['items']);
        $total = $first['total'];
        if (empty($items)) {
            return ['ok' => false, 'status' => 'empty', 'items' => [], 'error' => 'roster_empty', 'total' => $total];
        }
        if ($total !== null && count($items) < $total) {
            $pageSize = count($first['items']);
            $pages = (int)ceil($total / max(1, $pageSize));
            for ($p = 2; $p <= $pages && $p <= 200; $p++) {
                $next = crontab_cloud_accounts_page($companyId, $auth, $p, $pageSize);
                if (!$next['ok'] || empty($next['items'])) {
                    break;
                }
                $append($next['items']);
            }
            if (count($items) < $total) {
                return ['ok' => false, 'status' => 'incomplete', 'items' => $items, 'error' => 'roster_incomplete', 'total' => $total];
            }
        }
        return ['ok' => true, 'status' => 'ok', 'items' => $items, 'error' => '', 'total' => $total];
    }
    return ['ok' => false, 'status' => 'http_error', 'items' => [], 'error' => $error, 'total' => null];
}

/**
 * 平台推送的实际收件人：按企业范围与角色读取客户账号，统一为平台 user_id（与 auth/me、收件箱 adminid 同一口径）。
 * org/members 会忽略 X-Company-Id 返回令牌所属组织，不能用于跨企业解析。
 * 按 user_id 去重：同一人命中多家企业只算一个目标，companies 保留全部命中企业及各自的姓名、角色。
 * errors 每项含 status：failed 名册不可信（该企业不产生目标）、skipped 名册正常但没有人符合角色、warning 仅提示。
 * @return array{targets: array, company_ids: int[], errors: array, role: string}
 */
function crontab_resolve_platform_targets(array $task, $authorization = '')
{
    $role = isset($task['sendman']) ? trim((string)$task['sendman']) : '';
    $scope = crontab_platform_scope_company_ids($task, $authorization);
    $companyIds = $scope['ids'];
    $errors = [];
    if ($scope['error'] !== '') {
        $errors[] = ['company_id' => 0, 'error' => $scope['error'], 'status' => 'failed'];
        return ['targets' => [], 'company_ids' => [], 'errors' => $errors, 'role' => $role];
    }
    if (!crontab_platform_task_has_rule($task)) {
        return ['targets' => [], 'company_ids' => $companyIds, 'errors' => $errors, 'role' => $role];
    }
    $byUser = [];
    foreach ($companyIds as $companyId) {
        $auths = array_values(array_unique(array_filter([
            crontab_cloud_auth($companyId),
            (string)$authorization,
            crontab_cloud_auth(0),
        ], 'strlen')));
        $res = crontab_cloud_company_accounts($companyId, $auths);
        if (!$res['ok']) {
            $errors[] = ['company_id' => $companyId, 'error' => $res['error'], 'status' => 'failed'];
            continue;
        }
        $matched = 0;
        foreach ($res['items'] as $vv) {
            if (!is_array($vv)) {
                continue;
            }
            $level = isset($vv['permission_level']) ? (string)$vv['permission_level'] : '';
            if (!crontab_platform_role_match($role, $level)) {
                continue;
            }
            $uid = (isset($vv['user_id']) && $vv['user_id'] !== null) ? trim((string)$vv['user_id']) : '';
            if ($uid === '') {
                continue;
            }
            $name = '';
            foreach (['display_name', 'name', 'real_name', 'username'] as $k) {
                if (isset($vv[$k]) && trim((string)$vv[$k]) !== '') {
                    $name = trim((string)$vv[$k]);
                    break;
                }
            }
            $openid = '';
            if (!empty($vv['weixin_oa_openid'])) {
                $openid = (string)$vv['weixin_oa_openid'];
            } elseif (!empty($vv['openid'])) {
                $openid = (string)$vv['openid'];
            }
            $hit = [
                'company_id' => $companyId,
                'iam_user_id' => isset($vv['iam_user_id']) ? (string)$vv['iam_user_id'] : '',
                'name' => $name,
                'role' => $level,
                'openid' => $openid,
            ];
            if (!isset($byUser[$uid])) {
                $byUser[$uid] = ['user_id' => $uid, 'companies' => []];
            }
            $byUser[$uid]['companies'][$companyId] = $hit;
            $matched++;
        }
        if ($matched === 0) {
            $errors[] = ['company_id' => $companyId, 'error' => 'no_matching_role', 'status' => 'skipped'];
        }
    }
    $targets = [];
    foreach ($byUser as $uid => $u) {
        $companies = array_values($u['companies']);
        $first = $companies[0];
        $openid = '';
        foreach ($companies as $c) {
            if ($c['openid'] !== '') {
                $openid = $c['openid'];
                break;
            }
        }
        $targets[] = [
            'company_id' => $first['company_id'],
            'user_id' => (string)$uid,
            'iam_user_id' => $first['iam_user_id'],
            'name' => $first['name'],
            'role' => $first['role'],
            'openid' => $openid,
            'companies' => $companies,
        ];
    }
    return ['targets' => $targets, 'company_ids' => $companyIds, 'errors' => $errors, 'role' => $role];
}

/**
 * 套餐到期触发节点里的全部提前天数。
 * 「到期前 15 / 7 / 1 天」→ [15, 7, 1]；纯数字仍表示单天。
 * @param mixed $raw
 * @return int[]
 */
function crontab_package_expiry_offsets($raw)
{
    $text = trim((string)$raw);
    if ($text === '') {
        return [];
    }
    if (is_numeric($text)) {
        $days = intval($text);
        return $days > 0 ? [$days] : [];
    }
    if (!preg_match_all('/\d+/', $text, $matches)) {
        return [];
    }
    $days = [];
    foreach ($matches[0] as $item) {
        $n = intval($item);
        if ($n > 0 && $n <= 3650 && !in_array($n, $days, true)) {
            $days[] = $n;
        }
    }
    return $days;
}

function crontab_customer_expires_at(array $customer)
{
    foreach (['expires_at', 'expire_at', 'expired_at', 'current_expires_at'] as $key) {
        if (isset($customer[$key]) && $customer[$key] !== '' && $customer[$key] !== null) {
            return (string)$customer[$key];
        }
    }
    return '';
}

function crontab_cloud_get_customer($companyId, $authorization = '')
{
    $companyId = intval($companyId);
    if ($companyId <= 0) {
        return [];
    }
    $info = crontab_cloud_curlget(
        'http://127.0.0.1:8081/api/v1/platform/customers/' . $companyId,
        $authorization
    );
    if ($info['code'] != 1 || !is_array($info['data'])) {
        return [];
    }
    $data = $info['data'];
    if (isset($data['data']) && is_array($data['data'])) {
        $data = $data['data'];
    }
    if (isset($data['company_id']) || isset($data['expires_at'])) {
        return $data;
    }
    if (isset($data['item']) && is_array($data['item'])) {
        return $data['item'];
    }
    return [];
}

/**
 * 当前到期日减去触发节点后，是否就是今天 00:00 这一次。
 * 查不到客户时返回 true，避免接口波动吞掉已排好的提醒。
 */
function crontab_package_expiry_is_due(array $task, $companyId, $authorization = '')
{
    $offsets = crontab_package_expiry_offsets(isset($task['triggercondition']) ? $task['triggercondition'] : '');
    if (empty($offsets)) {
        return false;
    }
    $customer = crontab_cloud_get_customer($companyId, $authorization);
    if (empty($customer)) {
        return true;
    }
    $expires = crontab_customer_expires_at($customer);
    if ($expires === '') {
        return false;
    }
    $base = strtotime($expires);
    if ($base === false) {
        return false;
    }
    $expiresDate = date('Y-m-d', $base);
    $today = date('Y-m-d');
    foreach ($offsets as $days) {
        $fire = date('Y-m-d', strtotime($expiresDate . ' -' . $days . ' days'));
        if ($fire === $today) {
            return true;
        }
    }
    return false;
}

/**
 * 这次 00:00 的定时点已经走过，停用对应 timingtask，避免明年同月日再跑。
 */
function crontab_package_expiry_consume_slot(PDO $pdo, $companyId, $taskId)
{
    crontab_consume_calendar_slot($pdo, 'package_expiry', $companyId, $taskId);
}

function crontab_consume_form_job(PDO $pdo, $companyId, $taskId, $jobId)
{
    $stmt = $pdo->prepare("UPDATE timingtask SET t_status = '停用' WHERE t_tasktype = 'form' AND t_status = '启用' AND t_cid = :cid AND t_taskid = :taskid AND t_jobid = :jobid");
    $stmt->execute([
        ':cid' => intval($companyId),
        ':taskid' => intval($taskId),
        ':jobid' => intval($jobId),
    ]);
    if ($stmt->rowCount() < 1) {
        return;
    }
    $root = dirname(__DIR__);
    $h2o = $root . '/vendor/ybluesky/h2o/h2o.php';
    $web = $root . '/configs/web.php';
    if (!is_file($h2o) || !is_file($web)) {
        return;
    }
    try {
        if (!class_exists('H2O', false)) {
            require_once $h2o;
        }
        $cfg = \H2O::getAppConfigs();
        if (!is_array($cfg) || empty($cfg)) {
            \H2O::setAppConfigs(include $web);
            \H2O::init();
        }
        $db = new \app\unit\models\Timingtask();
        $db->updateCrontabFiles();
    } catch (\Exception $e) {
    }
}

function crontab_named_lock(PDO $pdo, $name, $timeout = 20)
{
    $name = substr(preg_replace('/[^a-zA-Z0-9_]/', '', (string)$name), 0, 64);
    if ($name === '') {
        return false;
    }
    $stmt = $pdo->query('SELECT GET_LOCK(' . $pdo->quote($name) . ', ' . max(0, intval($timeout)) . ')');
    return intval($stmt->fetchColumn()) === 1;
}

function crontab_named_unlock(PDO $pdo, $name)
{
    $name = substr(preg_replace('/[^a-zA-Z0-9_]/', '', (string)$name), 0, 64);
    if ($name === '') {
        return;
    }
    $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($name) . ')');
}

function crontab_consume_calendar_slot(PDO $pdo, $tasktype, $companyId, $taskId)
{
    $hour = date('H');
    $minute = date('i');
    $stmt = $pdo->prepare("UPDATE timingtask SET t_status = '停用' WHERE t_tasktype = :tasktype AND t_status = '启用' AND t_taskid = :taskid AND t_cid = :cid AND t_month = :month AND t_day = :day AND t_hour IN (:hour, :hour_short) AND t_minute IN (:minute, :minute_short)");
    $stmt->execute([
        ':tasktype' => (string)$tasktype,
        ':taskid' => intval($taskId),
        ':cid' => intval($companyId),
        ':month' => date('m'),
        ':day' => date('d'),
        ':hour' => $hour,
        ':hour_short' => (string)intval($hour),
        ':minute' => $minute,
        ':minute_short' => (string)intval($minute),
    ]);
    if ($stmt->rowCount() < 1) {
        return;
    }
    $root = dirname(__DIR__);
    $h2o = $root . '/vendor/ybluesky/h2o/h2o.php';
    $web = $root . '/configs/web.php';
    if (!is_file($h2o) || !is_file($web)) {
        return;
    }
    try {
        if (!class_exists('H2O', false)) {
            require_once $h2o;
        }
        $cfg = \H2O::getAppConfigs();
        if (!is_array($cfg) || empty($cfg)) {
            \H2O::setAppConfigs(include $web);
            \H2O::init();
        }
        $db = new \app\unit\models\Timingtask();
        $db->updateCrontabFiles();
    } catch (\Exception $e) {
    }
}

/**
 * 宽限频率：1/2/3 为间隔天数，last 为仅宽限期最后一天。
 * @param array $task
 * @return int|string
 */
function crontab_package_grace_step(array $task)
{
    $text = trim((isset($task['repeat']) ? (string)$task['repeat'] : '') . '|' . (isset($task['triggercondition']) ? (string)$task['triggercondition'] : ''));
    if (preg_match('/最后|不重复/u', $text)) {
        return 'last';
    }
    if (preg_match('/每\s*(\d+)\s*天/u', $text, $m)) {
        $n = intval($m[1]);
        return $n > 0 ? $n : 1;
    }
    return 1;
}

function crontab_customer_plan_id(array $customer)
{
    foreach (['plan_id', 'planId'] as $key) {
        if (isset($customer[$key]) && is_numeric($customer[$key]) && intval($customer[$key]) > 0) {
            return intval($customer[$key]);
        }
    }
    return 0;
}

/**
 * 套餐配置「费用与周期 → 宽限天数」。查不到返回 -1，配置为 0 返回 0。
 */
function crontab_cloud_plan_grace_days($planId, $authorization = '')
{
    $planId = intval($planId);
    if ($planId <= 0) {
        return 0;
    }
    $info = crontab_cloud_curlget('http://127.0.0.1:8081/api/v1/plans/' . $planId, $authorization);
    if ($info['code'] != 1 || !is_array($info['data'])) {
        return -1;
    }
    $data = $info['data'];
    if (isset($data['data']) && is_array($data['data'])) {
        $data = $data['data'];
    }
    if (isset($data['item']) && is_array($data['item']) && !isset($data['grace_days'])) {
        $data = $data['item'];
    }
    if (!isset($data['grace_days']) || !is_numeric($data['grace_days'])) {
        return -1;
    }
    $days = intval($data['grace_days']);
    return $days > 0 ? $days : 0;
}

/**
 * 到期日次日起，共 grace_days 天，且今天落在频率上。
 * 套餐配置查不到时返回 true，避免接口波动吞掉已排好的提醒。
 */
function crontab_package_grace_is_due(array $task, $companyId, $authorization = '')
{
    $customer = crontab_cloud_get_customer($companyId, $authorization);
    if (empty($customer)) {
        return true;
    }
    $expires = crontab_customer_expires_at($customer);
    $base = $expires !== '' ? strtotime($expires) : false;
    if ($base === false) {
        return false;
    }
    $graceDays = crontab_cloud_plan_grace_days(crontab_customer_plan_id($customer), $authorization);
    if ($graceDays < 0) {
        return true;
    }
    if ($graceDays === 0) {
        return false;
    }
    $expiresDate = date('Y-m-d', $base);
    $first = strtotime($expiresDate . ' +1 day');
    $last = strtotime($expiresDate . ' +' . $graceDays . ' days');
    $today = strtotime(date('Y-m-d'));
    if ($first === false || $last === false || $today < $first || $today > $last) {
        return false;
    }
    $step = crontab_package_grace_step($task);
    if ($step === 'last') {
        return $today === $last;
    }
    $offset = (int)round(($today - $first) / 86400);
    return $offset % intval($step) === 0;
}

function crontab_cloud_getmembers($company_id, $authorization = '')
{
    $baseUrl = 'http://127.0.0.1:8081/api/v1/platform/customers/' . $company_id . '/accounts';
    $info = crontab_cloud_curlget($baseUrl, $authorization);
    if ($info['code'] != 1) {
        return [];
    }
    $data = (isset($info['data']) && is_array($info['data'])) ? $info['data'] : [];
    if (isset($data['items']) && is_array($data['items'])) {
        return $data['items'];
    }
    return [];
}

function crontab_cloud_getorganizationmembers($dept_id, $authorization = '', $company_id = '')
{
    $dept_id = trim((string)$dept_id);
    if ($dept_id === '') {
        return [];
    }
    return crontab_cloud_getpageall(
        'http://127.0.0.1:8081/api/v1/org/members',
        $authorization,
        $company_id,
        ['dept_id' => $dept_id]
    );
}

function crontab_collect_recipients(array $userlist)
{
    $ids = [];
    $openids = [];
    foreach ($userlist as $vv) {
        if (!is_array($vv)) {
            continue;
        }
        $uid = '';
        if (isset($vv['user_id']) && $vv['user_id'] !== '' && $vv['user_id'] !== null) {
            $uid = (string)$vv['user_id'];
        } elseif (isset($vv['id']) && $vv['id'] !== '' && $vv['id'] !== null) {
            $uid = (string)$vv['id'];
        }
        if ($uid === '') {
            continue;
        }
        $ids[] = $uid;
        if (isset($vv['weixin_oa_openid']) && $vv['weixin_oa_openid'] !== '') {
            $openids[] = (string)$vv['weixin_oa_openid'];
        } elseif (isset($vv['openid']) && $vv['openid'] !== '') {
            $openids[] = (string)$vv['openid'];
        }
    }
    return [crontab_join_ids($ids), crontab_join_ids($openids)];
}

/**
 * 企业端执行前按 sendmantype 刷新 sendmanids / sendmanopenids。
 * @return string[] 用户 ID 列表（可能为空，调用方应回退库内 sendmanids）
 */
function crontab_refresh_company_recipients(PDO $pdo, $cid, array $task)
{
    $sendmantype = isset($task['sendmantype']) ? $task['sendmantype'] : '';
    $auth = crontab_cloud_auth($cid);
    $userlist = [];
    if ($sendmantype === 'all') {
        $userlist = crontab_cloud_getmembers($cid, $auth);
    } elseif ($sendmantype === 'organization') {
        $deptid = isset($task['sendmandeptid']) ? $task['sendmandeptid'] : '';
        foreach (explode(',', (string)$deptid) as $dept) {
            $dept = trim($dept);
            if ($dept === '') {
                continue;
            }
            $part = crontab_cloud_getorganizationmembers($dept, $auth, $cid);
            if (is_array($part)) {
                $userlist = array_merge($userlist, $part);
            }
        }
    } else {
        return [];
    }
    list($ids, $openids) = crontab_collect_recipients($userlist);
    if ($ids === '') {
        return [];
    }
    try {
        $stmt = $pdo->prepare('UPDATE taskmessage SET sendmanids = :ids, sendmanopenids = :oids WHERE id = :id');
        $stmt->execute([
            ':ids' => $ids,
            ':oids' => $openids,
            ':id' => isset($task['id']) ? $task['id'] : 0,
        ]);
    } catch (PDOException $e) {
        fwrite(STDERR, 'refresh_recipients:' . $e->getMessage() . PHP_EOL);
    }
    return explode(',', $ids);
}
