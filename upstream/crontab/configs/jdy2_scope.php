<?php
/**
 * jdy2 新增文件（XL，RG-3）：消息中心「谁能管哪些任务」。jdy2_guard.php 只管登录和企业，这里管身份、权限和系统范围。
 *
 * 来源：仓库 server/crontab-patches/files/configs/jdy2_scope.php，由 apply-patches.php 复制并在 Api.php 里打上调用。
 *
 * 规则：
 *  企业任务  企业超管全部能管；有「消息推送」权限的管理员只管可搭建范围内系统的任务。没有关联系统的任务（普通通知）有权限就能管。
 *            表单类任务没写清是哪个系统、或者直接指定了表单定义编号的，分不清归属，只有企业超管能管。普通员工一律不行。
 *  平台任务  平台超管能改；有「推送消息：查看」权限点的平台员工能看。平台的人操作别家企业的任务，按平台权限算。
 *  收件箱    每个人只动自己的，不受影响。收件箱要查任务的「要不要确认」「图片位置」，所以没有权限的人查任务清单时，
 *            只给他收到过的任务、只给这几项，不再给出全部任务。
 *  平台服务  表单提交后替提交人查任务、排作业、发提醒，带服务间口令（X-Internal-Service-Token）来，不看提交人的身份。
 *
 * 「能管什么」用登录人自己的凭证问网关 GET /api/v1/auth/manage-scope?for=push。问不到就拒绝。
 * 配置在 jdy2_guard_config.php：gateway_url、internal_token。
 */

require_once __DIR__ . '/jdy2_guard.php';

if (!function_exists('jdy2_scope_guard')) {

/** 只动自己的，登录就行 */
function jdy2_scope_personal_actions()
{
    return ['mymessagelist', 'mymessagebadge', 'mymessagemarkread', 'mymessagemarkconfirm',
        'updatecompanymessagesendstatus', 'updatemessagesendstatus', 'crontaboperaterecordlist'];
}

/** 只给平台服务调的 */
function jdy2_scope_service_actions()
{
    return ['addfactorymessage', 'acceptfieldeditor', 'disablecompanyformtasks'];
}

function jdy2_scope_platform_write_actions()
{
    return ['addmessage', 'delmessage', 'updatestatus', 'rebuildpackageexpiry', 'addmessagechangerecord', 'getcrontablist'];
}

function jdy2_scope_platform_read_actions()
{
    return ['messagesendrecordlist', 'messagesendrecorddetail', 'messagedeliverybatches', 'messagechangerecordlist'];
}

/** 按任务编号操作的企业动作 => 是不是只读 */
function jdy2_scope_task_actions()
{
    return ['companymessagedetail' => true, 'companymessagesendrecorddetail' => true, 'companymessagechangerecordlist' => true,
        'delcompanymessage' => false, 'updatecompanystatus' => false, 'addcompanymessagechangerecord' => false, 'pushmessage' => false];
}

/** 带着服务间口令来的 */
function jdy2_scope_is_service()
{
    $cfg = jdy2_guard_config();
    $want = isset($cfg['internal_token']) ? (string)$cfg['internal_token'] : '';
    $got = isset($_SERVER['HTTP_X_INTERNAL_SERVICE_TOKEN']) ? (string)$_SERVER['HTTP_X_INTERNAL_SERVICE_TOKEN'] : '';
    return $want !== '' && $got !== '' && hash_equals($want, $got);
}

/**
 * 登录人能管什么。问不到返回 null。
 * 测试可以设 $GLOBALS['jdy2_scope_transport'] = function ($url, $auth) { return [status, body]; }
 */
function jdy2_scope_fetch($auth)
{
    $cfg = jdy2_guard_config();
    $base = isset($cfg['gateway_url']) ? rtrim((string)$cfg['gateway_url'], '/') : '';
    if ($base === '' || (string)$auth === '') {
        return null;
    }
    $url = $base . '/api/v1/auth/manage-scope?for=push';
    if (isset($GLOBALS['jdy2_scope_transport'])) {
        list($status, $body) = call_user_func($GLOBALS['jdy2_scope_transport'], $url, $auth);
    } else {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: ' . $auth],
        ]);
        $body = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
    }
    $data = is_string($body) ? json_decode($body, true) : null;
    if ((int)$status !== 200 || !is_array($data) || !isset($data['user_id'], $data['platform']) || !is_array($data['platform'])) {
        jdy2_guard_log('scope_unavailable', ['status' => (int)$status]);
        return null;
    }
    return [
        'company_id' => (int)$data['company_id'],
        'user_id' => (int)$data['user_id'],
        'super' => $data['super'] === true,
        'push' => isset($data['message_push']) && $data['message_push'] === true,
        'design' => array_map('intval', isset($data['design_ids']) && is_array($data['design_ids']) ? $data['design_ids'] : []),
        'platform_read' => isset($data['platform']['read']) && $data['platform']['read'] === true,
        'platform_write' => isset($data['platform']['write']) && $data['platform']['write'] === true,
    ];
}

/**
 * 一个任务（库里的行，或者请求里的参数）用到的系统。分不清的放一个 0 进去，0 不在任何人的范围里。
 * @return int[]
 */
function jdy2_scope_task_systems(array $a)
{
    $sets = [$a];
    foreach (['filterRules', 'filter_rules', 'condition', 'receive_scope'] as $k) {
        if (isset($a[$k]) && $a[$k] !== '') {
            $v = is_array($a[$k]) ? $a[$k] : json_decode((string)$a[$k], true);
            if (is_array($v)) {
                $sets[] = $v;
            }
        }
    }
    // 前端把系统和栏目也存在 sendtype 尾巴上（::__meta=…），forms-service 在任务没写系统时认它
    if (isset($a['sendtype']) && is_string($a['sendtype']) && ($i = strpos($a['sendtype'], '::__meta=')) !== false) {
        $v = json_decode(urldecode(substr($a['sendtype'], $i + 9)), true);
        if (is_array($v)) {
            $sets[] = $v;
        }
    }
    $systems = [];
    $needs = isset($a['types']) && is_scalar($a['types'])
        && !in_array(trim((string)$a['types']), ['', 'auto', '自定义时间提醒', '自定义时间'], true);
    foreach ($sets as $set) {
        foreach (['systemid', 'systemId', 'system_id'] as $k) {
            if (isset($set[$k]) && $set[$k] !== '' && $set[$k] !== '0' && $set[$k] !== 0) {
                $systems[] = is_numeric($set[$k]) ? max(0, intval($set[$k])) : 0;
            }
        }
        foreach (['projectid', 'projectId', 'project_id', 'columnId', 'column_id'] as $k) {
            if (isset($set[$k]) && $set[$k] !== '' && $set[$k] !== '0' && $set[$k] !== 0) {
                $needs = true;
            }
        }
        foreach (['definitionId', 'definition_id'] as $k) {
            if (!empty($set[$k])) {
                $systems[] = 0; // 表单定义编号会直接拿去查数据，看不出是哪个系统的
            }
        }
    }
    if ($needs && empty($systems)) {
        $systems[] = 0;
    }
    return array_values(array_unique($systems));
}

/** 企业任务能不能管 */
function jdy2_scope_can_manage(array $scope, array $task)
{
    if ($scope['super']) {
        return true;
    }
    return $scope['push'] && array_diff(jdy2_scope_task_systems($task), $scope['design']) === [];
}

/**
 * 判定。null = 放行；否则 ['status','error','extra']。
 *
 * @param string   $action   动作名（小写）
 * @param array    $res      请求参数
 * @param array    $scope    jdy2_scope_fetch() 的结果
 * @param callable $loadTask function ($id) 按编号取本企业的任务，取不到返回 []
 */
function jdy2_scope_decide($action, array $res, array $scope, $loadTask)
{
    $deny = function ($detail) {
        return ['status' => 403, 'error' => 'permission_denied', 'extra' => ['detail' => $detail]];
    };
    $cid = (isset($res['cid']) && is_numeric($res['cid'])) ? intval($res['cid']) : 0;

    if (in_array($action, ['companymessagelist', 'messagelist', 'messagedetail'], true)) {
        return null; // 给多少由 jdy2_scope_filter_* 决定
    }
    if (in_array($action, jdy2_scope_service_actions(), true)) {
        return $deny('该操作只给平台服务调用');
    }
    if (in_array($action, jdy2_scope_platform_write_actions(), true) || ($action === 'pushmessage' && $cid <= 0)) {
        return $scope['platform_write'] ? null : $deny('没有平台消息的管理权限');
    }
    if (in_array($action, jdy2_scope_platform_read_actions(), true)) {
        return $scope['platform_read'] ? null : $deny('没有平台消息的查看权限');
    }
    if ($action === 'uploadfile') {
        return $scope['push'] || $scope['platform_write'] ? null : $deny('没有消息推送的管理权限');
    }

    // 下面都是企业任务
    $tasks = jdy2_scope_task_actions();
    $read = $action === 'companymessagesendrecordlist' || $action === 'recipientpreview' || !empty($tasks[$action]);
    if ($cid > 0 && $cid !== $scope['company_id']) {
        return $scope[$read ? 'platform_read' : 'platform_write'] ? null : $deny('没有平台消息的管理权限');
    }
    if ($action === 'companymessagesendrecordlist') {
        // 不带 adminid 就是查自己的
        $other = isset($res['adminid']) && is_numeric($res['adminid']) && (string)$res['adminid'] !== (string)$scope['user_id'];
        return !$other || $scope['super'] ? null : $deny('只能查看自己收到的消息');
    }
    if (!$scope['super'] && !$scope['push']) {
        return $deny('没有消息推送的管理权限，请联系企业超级管理员');
    }
    $out = '这个任务用到的系统不在您的可搭建范围内';
    if ($action === 'addcompanymessage') {
        return jdy2_scope_can_manage($scope, $res) ? null : $deny($out);
    }
    if ($action === 'recipientpreview') {
        $id = (isset($res['id']) && is_numeric($res['id'])) ? (int)$res['id'] : 0;
        $task = $id > 0 ? call_user_func($loadTask, $id) : [];
        return jdy2_scope_can_manage($scope, $res) && ($task === [] || jdy2_scope_can_manage($scope, $task)) ? null : $deny($out);
    }
    if (isset($tasks[$action])) {
        if ($action === 'pushmessage') { // 和上游取编号的写法一致
            $id = isset($res['tid']) ? (string)$res['tid'] : (isset($res['id']) ? (string)$res['id'] : '');
        } else {
            $id = (isset($res['id']) && is_numeric($res['id'])) ? (int)$res['id'] : 0;
        }
        $task = ($id === '' || $id === 0) ? [] : call_user_func($loadTask, $id);
        if ($task === []) {
            // 没有这个任务：上游照样会按请求里的内容发出去（pushmessage），或者列出全部记录
            return $scope['super'] && $action !== 'pushmessage' ? null : ['status' => 404, 'error' => 'not_found', 'extra' => ['detail' => '没有这个任务']];
        }
        return jdy2_scope_can_manage($scope, $task) ? null : $deny($out);
    }
    return $deny('不认识的操作'); // 上游新增的动作没登记到这里之前不开放
}

/** 本次请求的范围，给列表过滤用。null = 平台服务，不过滤 */
function jdy2_scope_current($set = null)
{
    static $current = null;
    if (func_num_args() > 0) {
        $current = $set;
    }
    return $current;
}

/** Api 构造函数里、jdy2_guard_check 放行之后调用。null = 放行 */
function jdy2_scope_guard($res, $user, $auth)
{
    $res = is_array($res) ? $res : [];
    $action = jdy2_guard_action();
    jdy2_scope_current(null);
    if (in_array($action, jdy2_scope_personal_actions(), true)) {
        return null;
    }
    if (jdy2_scope_is_service()) {
        return null;
    }
    $scope = jdy2_scope_fetch($auth);
    $cid = (isset($res['cid']) && is_numeric($res['cid'])) ? intval($res['cid']) : 0;
    if ($scope === null || (string)$scope['user_id'] !== (string)(isset($user['admin_id']) ? $user['admin_id'] : '')) {
        $denied = ['status' => 502, 'error' => 'scope_unavailable', 'extra' => ['detail' => '暂时无法核对权限，请稍后再试']];
    } else {
        jdy2_scope_current($scope + ['cid' => $cid]);
        $denied = jdy2_scope_decide($action, $res, $scope, function ($id) use ($cid) {
            return jdy2_scope_load_task($cid, $id);
        });
    }
    if ($denied === null) {
        return null;
    }
    $mode = jdy2_guard_config()['mode'];
    jdy2_guard_log('scope_denied', ['action' => $action, 'error' => $denied['error'], 'cid' => $cid,
        'user_id' => isset($user['admin_id']) ? $user['admin_id'] : '', 'mode' => $mode]);
    return $mode === 'log' ? null : $denied;
}

function jdy2_scope_load_task($cid, $id)
{
    if ($cid <= 0) {
        return [];
    }
    try {
        $stmt = crontab_pdo($cid)->prepare("SELECT * FROM taskmessage WHERE id = :id AND (isdel = '0' OR isdel IS NULL OR isdel = 0)");
        $stmt->execute([':id' => (string)$id]);
        $row = $stmt->fetch();
    } catch (\Exception $e) {
        return [];
    }
    return is_array($row) ? $row : [];
}

/** 这个人在这个库里收到过哪些任务。@return array<string, true> */
function jdy2_scope_received($cid, $userId)
{
    try {
        $stmt = crontab_pdo($cid)->prepare("SELECT DISTINCT taskmessage_id FROM taskmessagesendrecord WHERE adminid = :uid");
        $stmt->execute([':uid' => (string)$userId]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (\Exception $e) {
        return [];
    }
    return array_fill_keys(array_map('strval', $ids), true);
}

/** 收件箱显示要用的几项；别的（接收人、规则、目标企业名单）都不给 */
function jdy2_scope_inbox_fields(array $row, $companyId)
{
    $out = [];
    foreach (['id', 'title', 'types', 'autotypes', 'confirm', 'imageposition', 'sendcompany', 'sendtype', 'status'] as $k) {
        if (array_key_exists($k, $row)) {
            $out[$k] = $row[$k];
        }
    }
    if (isset($out['sendtype']) && is_string($out['sendtype']) && ($i = strpos($out['sendtype'], '::__meta=')) !== false) {
        $out['sendtype'] = substr($out['sendtype'], 0, $i); // 尾巴里是系统号、栏目号
    }
    $targets = isset($row['sendcompanyids']) ? array_map('trim', explode(',', (string)$row['sendcompanyids'])) : [];
    $out['sendcompanyids'] = in_array((string)$companyId, $targets, true) ? (string)$companyId : '';
    return $out;
}

/**
 * XL 第 10 节：Api.companymessagesendrecordlist 把每条发送记录所属的任务整行并进来。
 * 查自己记录的普通员工（以及管不了这个任务的管理员）只给显示要用的几项；
 * 全部收件人、openid、筛选规则、系统号、已读 / 已确认名单都不给。企业超管、能管这个任务的管理员、平台服务原样。
 * 调用时机：控制器取到任务那一行之后、并进记录之前。
 */
function jdy2_scope_filter_sendrecord_task($task)
{
    if (!is_array($task) || $task === []) {
        return [];
    }
    $scope = jdy2_scope_current();
    if ($scope === null || $scope['super']) {
        return $task;
    }
    if ($scope['cid'] > 0 && $scope['cid'] !== $scope['company_id']) {
        return $task; // 平台查看别家企业：判定那一步已经要求平台查看权限
    }
    if ($scope['push'] && jdy2_scope_can_manage($scope, $task)) {
        return $task;
    }
    $out = [];
    foreach (['id', 'title', 'types', 'autotypes', 'sendgrade', 'level', 'content', 'contenttype', 'image', 'imageposition',
        'confirm', 'status', 'sendstyle', 'sendurl', 'sendtime'] as $k) {
        if (array_key_exists($k, $task)) {
            $out[$k] = $task[$k];
        }
    }
    return $out;
}

/** 企业任务清单 */
function jdy2_scope_filter_company($rows)
{
    $scope = jdy2_scope_current();
    $rows = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
    if ($scope === null || $scope['super'] && $scope['cid'] === $scope['company_id']) {
        return $rows;
    }
    if ($scope['cid'] !== $scope['company_id']) {
        return $scope['platform_read'] ? $rows : [];
    }
    if ($scope['push']) {
        return array_values(array_filter($rows, function ($row) use ($scope) {
            return jdy2_scope_can_manage($scope, $row);
        }));
    }
    return jdy2_scope_only_received($rows, $scope, $scope['cid']);
}

/** 平台任务清单 */
function jdy2_scope_filter_platform($rows)
{
    $scope = jdy2_scope_current();
    $rows = array_values(array_filter(is_array($rows) ? $rows : [], 'is_array'));
    if ($scope === null || $scope['platform_read']) {
        return $rows;
    }
    return jdy2_scope_only_received($rows, $scope, 0);
}

/** 平台任务详情（一行） */
function jdy2_scope_filter_platform_one($row)
{
    $out = is_array($row) && !empty($row) ? jdy2_scope_filter_platform([$row]) : [];
    return isset($out[0]) ? $out[0] : [];
}

function jdy2_scope_only_received(array $rows, array $scope, $cid)
{
    $mine = jdy2_scope_received($cid, $scope['user_id']);
    $out = [];
    foreach ($rows as $row) {
        if (isset($row['id'], $mine[(string)$row['id']])) {
            $out[] = jdy2_scope_inbox_fields($row, $scope['company_id']);
        }
    }
    return $out;
}

} // function_exists
