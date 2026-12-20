<?php
/**
 * 平台推送投递快照：每次发送一个批次，逐人逐渠道一行。
 * 姓名、角色取发送当时的值，之后账号变化不回写。
 */

if (!function_exists('crontab_send_inbox_one')) {
    require __DIR__ . '/cli_send.php';
}

function crontab_delivery_ensure_table(PDO $pdo)
{
    static $done = [];
    $key = spl_object_hash($pdo);
    if (isset($done[$key])) {
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS taskmessagedelivery(
        `id` int(11) NOT NULL AUTO_INCREMENT COMMENT '自增ID',
        `batch_id` varchar(64) NOT NULL COMMENT '发送批次',
        `taskmessage_id` varchar(100) NOT NULL COMMENT '任务ID',
        `trigger_type` varchar(32) DEFAULT NULL COMMENT '触发方式(cron/push/package_expiry/package_grace)',
        `company_id` varchar(32) DEFAULT '0' COMMENT '目标企业ID',
        `user_id` varchar(100) DEFAULT '' COMMENT '平台用户ID(与auth/me、收件箱adminid同一口径)',
        `iam_user_id` varchar(100) DEFAULT '' COMMENT 'IAM用户ID',
        `user_name` varchar(255) DEFAULT '' COMMENT '发送时姓名',
        `role` varchar(64) DEFAULT '' COMMENT '发送时角色',
        `channel` varchar(32) DEFAULT '' COMMENT '渠道(站内信/微信/resolve)',
        `status` varchar(16) DEFAULT '' COMMENT 'sent/failed/skipped',
        `error` text DEFAULT NULL COMMENT '失败或跳过原因',
        `inbox_recordid` int(11) DEFAULT NULL COMMENT '站内信记录ID',
        `sent_at` datetime DEFAULT NULL COMMENT '发送时间',
        PRIMARY KEY (`id`),
        KEY `task_batch` (`taskmessage_id`, `batch_id`),
        KEY `batch_id` (`batch_id`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done[$key] = true;
}

function crontab_delivery_new_batch_id()
{
    return date('YmdHis') . '-' . bin2hex(random_bytes(4));
}

function crontab_delivery_write(PDO $pdo, array $rows)
{
    if (empty($rows)) {
        return;
    }
    crontab_delivery_ensure_table($pdo);
    $stmt = $pdo->prepare('INSERT INTO taskmessagedelivery SET
        batch_id = :batch_id, taskmessage_id = :tid, trigger_type = :trigger_type,
        company_id = :company_id, user_id = :user_id, iam_user_id = :iam_user_id,
        user_name = :user_name, role = :role, channel = :channel, status = :status,
        error = :error, inbox_recordid = :inbox_recordid, sent_at = :sent_at');
    foreach ($rows as $r) {
        $stmt->execute([
            ':batch_id' => $r['batch_id'],
            ':tid' => (string)$r['taskmessage_id'],
            ':trigger_type' => (string)$r['trigger'],
            ':company_id' => (string)intval($r['company_id']),
            ':user_id' => (string)$r['user_id'],
            ':iam_user_id' => (string)$r['iam_user_id'],
            ':user_name' => (string)$r['user_name'],
            ':role' => (string)$r['role'],
            ':channel' => (string)$r['channel'],
            ':status' => (string)$r['status'],
            ':error' => (string)$r['error'],
            ':inbox_recordid' => $r['inbox_recordid'] === null ? null : intval($r['inbox_recordid']),
            ':sent_at' => $r['sent_at'],
        ]);
    }
}

/**
 * 把请求里显式给出的平台用户 ID 包装成目标（没有选人规则的测试发送）。
 */
function crontab_delivery_targets_from_ids(array $userIds, $companyId = 0)
{
    $out = [];
    $seen = [];
    foreach ($userIds as $uid) {
        $uid = trim((string)$uid);
        if ($uid === '' || isset($seen[$uid])) {
            continue;
        }
        $seen[$uid] = true;
        $hit = [
            'company_id' => intval($companyId),
            'iam_user_id' => '',
            'name' => '',
            'role' => '',
            'openid' => '',
        ];
        $out[] = $hit + ['user_id' => $uid, 'companies' => [$hit]];
    }
    return $out;
}

/** 解析阶段让某家企业不产生目标的错误（名册不可信），不含 skipped / warning。 */
function crontab_resolve_failed_errors(array $errors)
{
    $out = [];
    foreach ($errors as $err) {
        if (!isset($err['status']) || $err['status'] === 'failed') {
            $out[] = $err;
        }
    }
    return $out;
}

/** 目标的全部命中企业；老结构没有 companies 时退回单企业。 */
function crontab_target_companies(array $t)
{
    if (!empty($t['companies']) && is_array($t['companies'])) {
        return array_values($t['companies']);
    }
    return [[
        'company_id' => intval($t['company_id']),
        'iam_user_id' => isset($t['iam_user_id']) ? $t['iam_user_id'] : '',
        'name' => isset($t['name']) ? $t['name'] : '',
        'role' => isset($t['role']) ? $t['role'] : '',
        'openid' => isset($t['openid']) ? $t['openid'] : '',
    ]];
}

/**
 * 按同一批目标投递站内信 / 微信，并写入快照。
 * 每人每渠道只发一次；快照按命中企业各写一行，同一人同一渠道的多行共享 inbox_recordid 和结果。
 * $resolveErrors 记为 channel=resolve 的行：failed 名册不可信，skipped 没有人符合角色，warning 仅提示（记 skipped）。
 * 成功后把 taskmessage.sendmanids / sendmanopenids 回写为本批成功投递的去重名单。
 * @return array
 */
function crontab_platform_deliver(PDO $pdo, array $task, array $targets, $content, $trigger, $authorization = '', array $resolveErrors = [], $sendstyle = null)
{
    $taskId = isset($task['id']) ? (string)$task['id'] : '';
    $batchId = crontab_delivery_new_batch_id();
    $now = date('Y-m-d H:i:s');
    if ($sendstyle === null) {
        $sendstyle = crontab_sendstyle_list(isset($task['sendstyle']) ? $task['sendstyle'] : '');
    }
    if (empty($sendstyle)) {
        $sendstyle = ['站内信'];
    }
    $rows = [];
    $row = function ($companyId, $userId, array $hit, $channel, $status, $error, $recordid) use ($batchId, $taskId, $trigger, $now) {
        return [
            'batch_id' => $batchId,
            'taskmessage_id' => $taskId,
            'trigger' => $trigger,
            'company_id' => $companyId,
            'user_id' => $userId,
            'iam_user_id' => isset($hit['iam_user_id']) ? $hit['iam_user_id'] : '',
            'user_name' => isset($hit['name']) ? $hit['name'] : '',
            'role' => isset($hit['role']) ? $hit['role'] : '',
            'channel' => $channel,
            'status' => $status,
            'error' => $error,
            'inbox_recordid' => $recordid,
            'sent_at' => $now,
        ];
    };
    $perCompany = function (array $t, $channel, $status, $error, $recordid) use ($row) {
        $out = [];
        foreach (crontab_target_companies($t) as $hit) {
            $out[] = $row(intval($hit['company_id']), $t['user_id'], $hit, $channel, $status, $error, $recordid);
        }
        return $out;
    };
    foreach ($resolveErrors as $err) {
        $status = (isset($err['status']) && $err['status'] !== 'failed') ? 'skipped' : 'failed';
        $rows[] = $row(isset($err['company_id']) ? intval($err['company_id']) : 0, '', [], 'resolve', $status,
            isset($err['error']) ? (string)$err['error'] : 'resolve_failed', null);
    }

    $inboxIds = [];
    $inboxFails = [];
    if (in_array('站内信', $sendstyle, true)) {
        foreach ($targets as $t) {
            $companies = crontab_target_companies($t);
            $viewCid = count($companies) === 1 ? intval($companies[0]['company_id']) : 0;
            $one = crontab_send_inbox_one($pdo, $task, 0, $t['user_id'], $content, $viewCid);
            $recordid = null;
            if (isset($one['id']) && preg_match('/_(\d+)$/', (string)$one['id'], $m)) {
                $recordid = intval($m[1]);
            }
            if (!empty($one['ok'])) {
                $inboxIds[] = isset($one['id']) ? $one['id'] : '';
                $rows = array_merge($rows, $perCompany($t, '站内信', 'sent', '', $recordid));
            } else {
                $error = isset($one['error']) ? (string)$one['error'] : 'publish_failed';
                $inboxFails[] = [
                    'company_ids' => array_map(function ($c) { return intval($c['company_id']); }, $companies),
                    'adminid' => $t['user_id'],
                    'phase' => isset($one['phase']) ? $one['phase'] : 'insert_inbox',
                    'error' => $error,
                ];
                $rows = array_merge($rows, $perCompany($t, '站内信', 'failed', $error, $recordid));
            }
        }
    }

    $weixin = null;
    if (in_array('微信', $sendstyle, true)) {
        $weixin = crontab_platform_deliver_weixin($task, $targets, $content, $authorization);
        foreach ($targets as $t) {
            $st = isset($weixin['users'][$t['user_id']]) ? $weixin['users'][$t['user_id']] : ['status' => 'failed', 'error' => 'weixin_not_attempted'];
            $rows = array_merge($rows, $perCompany($t, '微信', $st['status'], $st['error'], null));
        }
    }

    try {
        crontab_delivery_write($pdo, $rows);
    } catch (PDOException $e) {
    }

    $successUsers = [];
    $successOpenids = [];
    $byStatus = ['sent' => [], 'failed' => [], 'skipped' => []];
    foreach ($rows as $r) {
        $key = $r['channel'] === 'resolve'
            ? ('resolve|' . $r['company_id'] . '|' . $r['error'])
            : ($r['user_id'] . '|' . $r['channel']);
        $status = isset($byStatus[$r['status']]) ? $r['status'] : 'skipped';
        $byStatus[$status][$key] = true;
        if ($status === 'sent') {
            $successUsers[$r['user_id']] = true;
        }
    }
    $sent = count($byStatus['sent']);
    $failed = count($byStatus['failed']);
    $skipped = count($byStatus['skipped']);
    if (is_array($weixin)) {
        foreach ($weixin['users'] as $uid => $st) {
            if ($st['status'] === 'sent' && !empty($st['openid'])) {
                $successOpenids[$st['openid']] = true;
            }
        }
    }
    if (!empty($successUsers) && $taskId !== '') {
        try {
            $upd = $pdo->prepare('UPDATE taskmessage SET sendmanids = :ids, sendmanopenids = :oids WHERE id = :id');
            $upd->execute([
                ':ids' => implode(',', array_keys($successUsers)),
                ':oids' => implode(',', array_keys($successOpenids)),
                ':id' => $taskId,
            ]);
        } catch (PDOException $e) {
        }
    }

    $targetCompanies = [];
    foreach ($targets as $t) {
        foreach (crontab_target_companies($t) as $hit) {
            if (intval($hit['company_id']) > 0) {
                $targetCompanies[intval($hit['company_id'])] = true;
            }
        }
    }
    $failedCompanies = [];
    foreach (crontab_resolve_failed_errors($resolveErrors) as $err) {
        $failedCompanies[] = ['company_id' => intval($err['company_id']), 'error' => (string)$err['error']];
    }

    return [
        'batch_id' => $batchId,
        'targets' => count($targets),
        'target_companies' => count($targetCompanies),
        'sent' => $sent,
        'failed' => $failed,
        'skipped' => $skipped,
        'success_users' => count($successUsers),
        'failed_companies' => $failedCompanies,
        'resolve_errors' => $resolveErrors,
        'inbox' => in_array('站内信', $sendstyle, true)
            ? ['ok' => empty($inboxFails), 'ids' => $inboxIds, 'errors' => $inboxFails]
            : null,
        'weixin' => $weixin,
    ];
}

/**
 * 微信每人只发一次：按命中企业顺序找到第一家有 openid 的企业，用该企业的公众号发送。
 * 找不到 openid 的人记为 skipped。users 以 user_id 为键。
 * @return array{ok: bool, results: array, users: array}
 */
function crontab_platform_deliver_weixin(array $task, array $targets, $content, $authorization)
{
    $title = isset($task['title']) ? (string)$task['title'] : '';
    $link = isset($task['sendurl']) ? (string)$task['sendurl'] : '';
    $image = isset($task['image']) ? (string)$task['image'] : '';
    $auths = [];
    $maps = [];
    $authFor = function ($companyId) use (&$auths, $authorization) {
        if (!isset($auths[$companyId])) {
            $a = crontab_cloud_auth($companyId);
            $auths[$companyId] = $a !== '' ? $a : (string)$authorization;
        }
        return $auths[$companyId];
    };
    $users = [];
    $groups = [];
    foreach ($targets as $t) {
        $chosen = 0;
        $oid = '';
        foreach (crontab_target_companies($t) as $hit) {
            $companyId = intval($hit['company_id']);
            if ($companyId <= 0) {
                continue;
            }
            $oid = isset($hit['openid']) ? (string)$hit['openid'] : '';
            if ($oid === '') {
                if (!isset($maps[$companyId])) {
                    $auth = $authFor($companyId);
                    $maps[$companyId] = $auth !== '' ? crontab_weixin_openid_map(crontab_cloud_getmembers($companyId, $auth)) : [];
                }
                $oid = isset($maps[$companyId][$t['user_id']]) ? $maps[$companyId][$t['user_id']] : '';
            }
            if ($oid !== '') {
                $chosen = $companyId;
                break;
            }
        }
        if ($chosen === 0) {
            $users[$t['user_id']] = ['status' => 'skipped', 'error' => 'no_openid', 'openid' => ''];
            continue;
        }
        $groups[$chosen][$t['user_id']] = $oid;
    }
    $results = [];
    $allOk = true;
    foreach ($groups as $companyId => $owners) {
        $auth = $authFor($companyId);
        if ($auth === '') {
            foreach ($owners as $uid => $oid) {
                $users[$uid] = ['status' => 'failed', 'error' => 'weixin_auth_missing', 'openid' => $oid];
            }
            $allOk = false;
            continue;
        }
        $one = crontab_weixin_send_company($companyId, $auth, $title, $content, array_values($owners), $link, $image);
        $one['company_id'] = $companyId;
        $results[] = $one;
        $ok = !empty($one['ok']);
        if (!$ok) {
            $allOk = false;
        }
        foreach ($owners as $uid => $oid) {
            $users[$uid] = $ok
                ? ['status' => 'sent', 'error' => '', 'openid' => $oid]
                : ['status' => 'failed', 'error' => isset($one['error']) ? (string)$one['error'] : 'weixin_failed', 'openid' => $oid];
        }
    }
    return ['ok' => $allOk, 'results' => $results, 'users' => $users];
}

/**
 * 任务 ID 条件：可传单个 ID，也可传自动消息规则历次保存的全部 ID。
 * @return array{0: string, 1: array}
 */
function crontab_delivery_task_in($taskIds)
{
    $ids = [];
    foreach ((array)$taskIds as $id) {
        $id = (string)intval($id);
        if ($id !== '0' && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    if (empty($ids)) {
        $ids = ['0'];
    }
    return [implode(',', array_fill(0, count($ids), '?')), $ids];
}

/**
 * 某任务的投递快照（新批次在前）。
 * @return array
 */
function crontab_delivery_rows(PDO $pdo, $taskIds)
{
    crontab_delivery_ensure_table($pdo);
    list($in, $params) = crontab_delivery_task_in($taskIds);
    $stmt = $pdo->prepare('SELECT * FROM taskmessagedelivery WHERE taskmessage_id IN (' . $in . ') ORDER BY sent_at DESC, id ASC');
    $stmt->execute($params);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * 发送记录详情：快照逐人逐渠道 + 站内信已读状态；快照上线前的旧站内信记录标 snapshot=false。
 * @return array{items: array, summary: array}
 */
function crontab_delivery_detail(PDO $pdo, $taskIds)
{
    crontab_inbox_ensure_columns($pdo);
    $rows = crontab_delivery_rows($pdo, $taskIds);
    list($in, $params) = crontab_delivery_task_in($taskIds);
    $stmt = $pdo->prepare("SELECT recordid, taskmessage_id, adminid, viewcid, used, usedtime, confirmend, confirmendtime, timer
        FROM taskmessagesendrecord
        WHERE taskmessage_id IN (" . $in . ") AND (isdel = '0' OR isdel IS NULL OR isdel = 0)
        ORDER BY timer DESC, recordid DESC");
    $stmt->execute($params);
    $inbox = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $inbox[intval($r['recordid'])] = $r;
    }
    $items = [];
    $linked = [];
    foreach ($rows as $r) {
        $rid = ($r['inbox_recordid'] !== null && $r['inbox_recordid'] !== '') ? intval($r['inbox_recordid']) : 0;
        $rec = ($rid > 0 && isset($inbox[$rid])) ? $inbox[$rid] : null;
        if ($rid > 0) {
            $linked[$rid] = true;
        }
        $items[] = [
            'snapshot' => true,
            'taskmessage_id' => (string)$r['taskmessage_id'],
            'batch_id' => $r['batch_id'],
            'trigger' => $r['trigger_type'],
            'sent_at' => $r['sent_at'],
            'company_id' => intval($r['company_id']),
            'user_id' => (string)$r['user_id'],
            'iam_user_id' => (string)$r['iam_user_id'],
            'user_name' => (string)$r['user_name'],
            'role' => (string)$r['role'],
            'channel' => (string)$r['channel'],
            'status' => (string)$r['status'],
            'error' => (string)$r['error'],
            'recordid' => $rid > 0 ? $rid : null,
            'used' => $rec !== null ? (string)$rec['used'] : null,
            'usedtime' => $rec !== null ? $rec['usedtime'] : null,
            'confirmend' => $rec !== null ? (string)$rec['confirmend'] : null,
            'confirmendtime' => $rec !== null ? $rec['confirmendtime'] : null,
        ];
    }
    foreach ($inbox as $rid => $rec) {
        if (isset($linked[$rid])) {
            continue;
        }
        $view = intval($rec['viewcid']);
        $items[] = [
            'snapshot' => false,
            'taskmessage_id' => (string)$rec['taskmessage_id'],
            'batch_id' => null,
            'trigger' => null,
            'sent_at' => $rec['timer'],
            'company_id' => $view > 0 ? $view : null,
            'user_id' => (string)$rec['adminid'],
            'iam_user_id' => null,
            'user_name' => null,
            'role' => null,
            'channel' => '站内信',
            'status' => 'sent',
            'error' => '',
            'recordid' => $rid,
            'used' => (string)$rec['used'],
            'usedtime' => $rec['usedtime'],
            'confirmend' => (string)$rec['confirmend'],
            'confirmendtime' => $rec['confirmendtime'],
        ];
    }
    return ['items' => $items, 'summary' => crontab_delivery_summary($items)];
}

/**
 * 明细所属批次。快照行用 batch_id；快照上线前的旧记录按「发送分钟 + 可见企业」归为历史批次 legacy-{YmdHi}-{viewcid}。
 */
function crontab_delivery_item_batch($it)
{
    if (!empty($it['batch_id'])) {
        return (string)$it['batch_id'];
    }
    $ts = strtotime((string)$it['sent_at']);
    return 'legacy-' . ($ts !== false ? date('YmdHi', $ts) : '000000000000') . '-' . intval($it['company_id']);
}

function crontab_delivery_filter_batch(array $items, $batchId)
{
    $batchId = (string)$batchId;
    return array_values(array_filter($items, function ($it) use ($batchId) {
        return crontab_delivery_item_batch($it) === $batchId;
    }));
}

function crontab_delivery_trigger_label($trigger)
{
    $labels = [
        'cron' => '到点发送',
        'push' => '即时推送',
        'package_expiry' => '套餐到期提醒',
        'package_grace' => '套餐宽限提醒',
        'legacy' => '历史记录',
    ];
    return isset($labels[$trigger]) ? $labels[$trigger] : (string)$trigger;
}

/**
 * 某任务（含自动消息规则）的发送批次，新批次在前。
 * 每批带可读的发送时间、触发方式、目标企业和与 messagesendrecorddetail 同口径的统计。
 * @return array
 */
function crontab_delivery_batches(PDO $pdo, $taskIds)
{
    $detail = crontab_delivery_detail($pdo, $taskIds);
    $groups = [];
    foreach ($detail['items'] as $it) {
        $groups[crontab_delivery_item_batch($it)][] = $it;
    }
    $out = [];
    foreach ($groups as $batchId => $items) {
        $snapshot = !empty($items[0]['snapshot']);
        $trigger = $snapshot ? (string)$items[0]['trigger'] : 'legacy';
        $sentAt = '';
        $companies = [];
        foreach ($items as $it) {
            if ((string)$it['sent_at'] > $sentAt) {
                $sentAt = (string)$it['sent_at'];
            }
            if ($it['channel'] !== 'resolve' && !empty($it['company_id'])) {
                $companies[intval($it['company_id'])] = true;
            }
        }
        $ts = strtotime($sentAt);
        $s = crontab_delivery_summary($items);
        $out[] = [
            'batch_id' => $batchId,
            'taskmessage_id' => isset($items[0]['taskmessage_id']) ? (string)$items[0]['taskmessage_id'] : '',
            'snapshot' => $snapshot,
            'trigger' => $trigger,
            'trigger_label' => crontab_delivery_trigger_label($trigger),
            'sent_at' => $ts !== false ? date('Y-m-d H:i:s', $ts) : $sentAt,
            'company_ids' => array_keys($companies),
            'success_users' => $s['success_users'],
            'success_deliveries' => $s['success_deliveries'],
            'failed' => $s['failed'],
            'skipped' => $s['skipped'],
            'read' => $s['read'],
            'unread' => $s['unread'],
            'failed_companies' => $s['failed_companies'],
        ];
    }
    usort($out, function ($a, $b) {
        return strcmp($b['sent_at'], $a['sent_at']) ?: strcmp($b['batch_id'], $a['batch_id']);
    });
    return $out;
}

/**
 * 统计口径：一人命中多家企业时快照有多行，但只算一次投递。
 * 成功、失败、跳过按「批次 + 用户 + 渠道」去重；企业名册失败按「批次 + 企业 + 原因」去重；
 * 已读、未读按去重后的站内信 recordid 计算。
 */
function crontab_delivery_summary(array $items)
{
    $batches = [];
    $users = [];
    $byStatus = ['sent' => [], 'failed' => [], 'skipped' => []];
    $records = [];
    $companies = [];
    $failedCompanies = [];
    $legacy = 0;
    foreach ($items as $it) {
        $batch = !empty($it['batch_id']) ? (string)$it['batch_id'] : 'legacy';
        if ($batch !== 'legacy') {
            $batches[$batch] = true;
        }
        if (empty($it['snapshot'])) {
            $legacy++;
        }
        $isResolve = ($it['channel'] === 'resolve');
        $key = $isResolve
            ? ($batch . '|resolve|' . $it['company_id'] . '|' . $it['error'])
            : ($batch . '|' . $it['user_id'] . '|' . $it['channel'] . '|' . ($it['recordid'] !== null ? $it['recordid'] : ''));
        $status = isset($byStatus[$it['status']]) ? $it['status'] : 'skipped';
        $byStatus[$status][$key] = true;
        if ($isResolve) {
            if ($status === 'failed') {
                $failedCompanies[$batch . '|' . $it['company_id'] . '|' . $it['error']] = [
                    'batch_id' => $it['batch_id'],
                    'company_id' => intval($it['company_id']),
                    'error' => (string)$it['error'],
                ];
            }
            continue;
        }
        if (!empty($it['company_id'])) {
            $companies[intval($it['company_id'])] = true;
        }
        if ($status === 'sent') {
            if ($it['user_id'] !== '') {
                $users[$it['user_id']] = true;
            }
            if ($it['channel'] === '站内信' && $it['used'] !== null && $it['recordid'] !== null) {
                $records[$it['recordid']] = ((string)$it['used'] === '1');
            }
        }
    }
    $read = count(array_filter($records));
    return [
        'batches' => count($batches),
        'success_users' => count($users),
        'success_deliveries' => count($byStatus['sent']),
        'sent' => count($byStatus['sent']),
        'failed' => count($byStatus['failed']),
        'skipped' => count($byStatus['skipped']),
        'read' => $read,
        'unread' => count($records) - $read,
        'target_companies' => count($companies),
        'failed_companies' => array_values($failedCompanies),
        'legacy_records' => $legacy,
    ];
}

/**
 * 按人合并明细：每人一项，带全部命中企业（发送时的姓名、角色）和逐次投递结果。名册失败行不在此列，见 summary.failed_companies。
 */
function crontab_delivery_group_by_user(array $items)
{
    $out = [];
    foreach ($items as $it) {
        if ($it['channel'] === 'resolve' || $it['user_id'] === '') {
            continue;
        }
        $uid = $it['user_id'];
        if (!isset($out[$uid])) {
            $out[$uid] = [
                'user_id' => $uid,
                'iam_user_id' => $it['iam_user_id'],
                'user_name' => $it['user_name'],
                'snapshot' => !empty($it['snapshot']),
                'companies' => [],
                'deliveries' => [],
            ];
        }
        if ($it['company_id'] !== null && !isset($out[$uid]['companies'][$it['company_id']])) {
            $out[$uid]['companies'][$it['company_id']] = [
                'company_id' => $it['company_id'],
                'user_name' => $it['user_name'],
                'role' => $it['role'],
            ];
        }
        $dk = (string)$it['batch_id'] . '|' . $it['channel'] . '|' . ($it['recordid'] !== null ? $it['recordid'] : '');
        if (!isset($out[$uid]['deliveries'][$dk])) {
            $out[$uid]['deliveries'][$dk] = [
                'batch_id' => $it['batch_id'],
                'trigger' => $it['trigger'],
                'sent_at' => $it['sent_at'],
                'channel' => $it['channel'],
                'status' => $it['status'],
                'error' => $it['error'],
                'recordid' => $it['recordid'],
                'used' => $it['used'],
                'confirmend' => $it['confirmend'],
            ];
        }
    }
    foreach ($out as $uid => $u) {
        $out[$uid]['companies'] = array_values($u['companies']);
        $out[$uid]['deliveries'] = array_values($u['deliveries']);
    }
    return array_values($out);
}

/**
 * 最近一个批次的实际名单与成功、失败数。success_users 按人列出，companies 为全部命中企业。没有快照时返回 null。
 */
function crontab_delivery_last_batch(PDO $pdo, $taskIds)
{
    crontab_delivery_ensure_table($pdo);
    list($in, $params) = crontab_delivery_task_in($taskIds);
    $stmt = $pdo->prepare('SELECT batch_id, MAX(sent_at) sent_at FROM taskmessagedelivery WHERE taskmessage_id IN (' . $in . ') GROUP BY batch_id ORDER BY sent_at DESC, batch_id DESC LIMIT 1');
    $stmt->execute($params);
    $head = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$head) {
        return null;
    }
    $stmt = $pdo->prepare('SELECT * FROM taskmessagedelivery WHERE batch_id = :bid ORDER BY id ASC');
    $stmt->execute([':bid' => $head['batch_id']]);
    $items = [];
    $trigger = '';
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $trigger = (string)$r['trigger_type'];
        $items[] = [
            'snapshot' => true,
            'batch_id' => $r['batch_id'],
            'trigger' => $r['trigger_type'],
            'sent_at' => $r['sent_at'],
            'company_id' => intval($r['company_id']),
            'user_id' => (string)$r['user_id'],
            'iam_user_id' => (string)$r['iam_user_id'],
            'user_name' => (string)$r['user_name'],
            'role' => (string)$r['role'],
            'channel' => (string)$r['channel'],
            'status' => (string)$r['status'],
            'error' => (string)$r['error'],
            'recordid' => ($r['inbox_recordid'] !== null && $r['inbox_recordid'] !== '') ? intval($r['inbox_recordid']) : null,
            'used' => null,
            'confirmend' => null,
        ];
    }
    $summary = crontab_delivery_summary($items);
    $success = [];
    foreach (crontab_delivery_group_by_user($items) as $u) {
        $ok = false;
        foreach ($u['deliveries'] as $d) {
            if ($d['status'] === 'sent') {
                $ok = true;
                break;
            }
        }
        if ($ok) {
            $success[] = [
                'user_id' => $u['user_id'],
                'iam_user_id' => $u['iam_user_id'],
                'user_name' => $u['user_name'],
                'companies' => $u['companies'],
            ];
        }
    }
    return [
        'batch_id' => $head['batch_id'],
        'trigger' => $trigger,
        'sent_at' => $head['sent_at'],
        'success_users' => $success,
        'success_count' => count($success),
        'failed_count' => $summary['failed'],
        'skipped_count' => $summary['skipped'],
        'target_companies' => $summary['target_companies'],
        'failed_companies' => $summary['failed_companies'],
    ];
}
