#!/usr/bin/php
<?php
/**
 * 站内信定时任务执行入口（平台 cid=0；企业亦可调用）
 * cron：php sendmessage.php {cid} {taskmessage_id} 2>&1 | php addcrontabrecord.php …
 */
error_reporting(E_ALL & ~E_NOTICE);

require __DIR__ . '/configs/cli_pdo.php';
require __DIR__ . '/configs/cli_cloud.php';
require __DIR__ . '/configs/cli_filter.php';
require __DIR__ . '/configs/cli_send.php';
require __DIR__ . '/configs/cli_delivery.php';

$cid = isset($argv[1]) ? $argv[1] : '';
$taskmessage_id = isset($argv[2]) ? $argv[2] : '';
if (!is_numeric($cid) || !is_numeric($taskmessage_id)) {
    crontab_cli_feedback(false, 'invalid_params', [
        'usage' => 'sendmessage.php {cid} {taskmessage_id}',
        'hint' => 'cid 可为 0（平台库）；taskmessage_id 须为数字。cron 由 updateCrontabFiles 生成，勿把 adminid 当作第 2 个参数',
    ]);
    exit(1);
}

$targetCid = intval($cid);
$platformPdo = null;
try {
    $platformPdo = crontab_pdo(0);
} catch (PDOException $e) {
    if ($targetCid === 0) {
        crontab_cli_feedback(false, 'pdo_exception', [
            'detail' => $e->getMessage(),
            'hint' => '检查 configs/db.php 平台库 crontab 连接',
        ]);
        exit(1);
    }
}

$packageMarker = isset($argv[3]) ? (string)$argv[3] : '';
if ($packageMarker === 'package_expiry' || $packageMarker === 'package_grace') {
    if (!($platformPdo instanceof PDO)) {
        crontab_cli_feedback(false, 'pdo_exception', [
            'hint' => '套餐提醒必须读取平台库 taskmessage',
        ]);
        exit(1);
    }
    try {
        $packageStmt = $platformPdo->prepare("SELECT * FROM taskmessage WHERE id = :id AND status = '启用' AND (isdel = '0' OR isdel IS NULL OR isdel = 0)");
        $packageStmt->execute([':id' => $taskmessage_id]);
        $packageTask = $packageStmt->fetch();
    } catch (PDOException $e) {
        crontab_cli_feedback(false, 'pdo_exception', ['detail' => $e->getMessage()]);
        exit(1);
    }
    if (!is_array($packageTask)
        || !isset($packageTask['types'], $packageTask['autotypes'])
        || $packageTask['types'] !== 'auto'
        || $packageTask['autotypes'] !== $packageMarker) {
        crontab_cli_feedback(true, '', [
            'cid' => $targetCid,
            'taskid' => $taskmessage_id,
            'sent' => 0,
            'skipped_not_due' => true,
            'hint' => '套餐提醒规则未启用',
        ]);
        exit(0);
    }
    if ($targetCid <= 0) {
        crontab_cli_feedback(false, 'invalid_params', [
            'hint' => '套餐提醒的 cron 必须带目标企业 ID',
        ]);
        exit(1);
    }
    $auth = crontab_cloud_auth($targetCid);
    if ($auth === '') {
        $auth = crontab_cloud_auth(0);
    }
    $sendLock = 'pkg_' . $packageMarker . '_' . $targetCid . '_' . intval($taskmessage_id) . '_' . date('YmdHi');
    $sendLocked = crontab_named_lock($platformPdo, $sendLock, 25);
    $packageDue = ($packageMarker === 'package_grace')
        ? crontab_package_grace_is_due($packageTask, $targetCid, $auth)
        : crontab_package_expiry_is_due($packageTask, $targetCid, $auth);
    if (!$packageDue) {
        crontab_consume_calendar_slot($platformPdo, $packageMarker, $targetCid, $taskmessage_id);
        if ($sendLocked) {
            crontab_named_unlock($platformPdo, $sendLock);
        }
        crontab_cli_feedback(true, '', [
            'cid' => $targetCid,
            'taskid' => $taskmessage_id,
            'sent' => 0,
            'skipped_not_due' => true,
            'hint' => $packageMarker === 'package_grace'
                ? '当前不在套餐宽限期内，或未到该频率的提醒日，跳过'
                : '当前到期时间减去触发节点后不是今天，跳过',
        ]);
        exit(0);
    }
    $packageTask['sendcompany'] = 'specified';
    $packageTask['sendcompanyids'] = (string)$targetCid;
    $resolved = crontab_resolve_platform_targets($packageTask, $auth);
    $pending = [];
    foreach ($resolved['targets'] as $target) {
        if (crontab_inbox_sent_today($platformPdo, $taskmessage_id, $targetCid, $target['user_id'])) {
            continue;
        }
        $pending[] = $target;
    }
    if (empty($pending) && empty(crontab_resolve_failed_errors($resolved['errors'])) && !empty($resolved['targets'])) {
        crontab_consume_calendar_slot($platformPdo, $packageMarker, $targetCid, $taskmessage_id);
        if ($sendLocked) {
            crontab_named_unlock($platformPdo, $sendLock);
        }
        crontab_cli_feedback(true, '', [
            'cid' => $targetCid,
            'taskid' => $taskmessage_id,
            'sent' => 0,
            'skipped_duplicate' => true,
            'hint' => '该企业今天这个排期点已经发过，不再写第二条',
        ]);
        exit(0);
    }
    $content = isset($packageTask['content']) ? $packageTask['content'] : '';
    $delivery = crontab_platform_deliver($platformPdo, $packageTask, $pending, $content, $packageMarker, $auth, $resolved['errors']);
    $ok = ($delivery['failed'] === 0);
    if ($ok) {
        crontab_consume_calendar_slot($platformPdo, $packageMarker, $targetCid, $taskmessage_id);
    }
    if ($sendLocked) {
        crontab_named_unlock($platformPdo, $sendLock);
    }
    crontab_cli_feedback($ok, $ok ? '' : 'publish_failed', [
        'cid' => $targetCid,
        'taskid' => $taskmessage_id,
        'batch_id' => $delivery['batch_id'],
        'targets' => $delivery['targets'],
        'sent' => $delivery['sent'],
        'failed' => $delivery['failed'],
        'skipped' => $delivery['skipped'],
        'success_users' => $delivery['success_users'],
        'failed_companies' => $delivery['failed_companies'],
        'resolve_errors' => $resolved['errors'],
        'hint' => $packageMarker === 'package_grace'
            ? '套餐宽限提醒按套餐宽限天数、频率和固定时间发送一次'
            : '套餐到期提醒按到期日减触发天数，在当天 00:00 发送一次',
    ]);
    exit($ok ? 0 : 1);
}

try {
    $pdo = ($targetCid === 0) ? $platformPdo : crontab_pdo($cid);
} catch (PDOException $e) {
    crontab_cli_feedback(false, 'pdo_exception', [
        'detail' => $e->getMessage(),
        'hint' => '检查 configs/db.php 的 company 连接及库 company_' . $targetCid,
    ]);
    exit(1);
}

require_once __DIR__ . '/configs/jdy2_guard.php'; // jdy2-audit: Z-124 send once
if (!jdy2_send_once('sendmessage', $cid, $taskmessage_id, 0)) {
    crontab_cli_feedback(true, '', [
        'cid' => $cid,
        'taskid' => $taskmessage_id,
        'sent' => 0,
        'skipped_duplicate' => true,
        'hint' => '同一任务这一分钟已经执行过，或上一轮还没执行完，本次跳过',
    ]);
    exit(0);
}
$stmt = $pdo->prepare("SELECT * FROM taskmessage WHERE id = :id AND status = '启用' AND isdel = '0'");
$stmt->execute([':id' => $taskmessage_id]);

$found = false;
$sent = 0;
$failed = 0;
$skipped = 0;
$wxFailed = 0;
$failDetails = [];
$batchId = null;
$successUsers = null;
$targetCompanies = null;
$failedCompanies = [];

while ($arr = $stmt->fetch()) {
    $found = true;
    require_once __DIR__ . '/configs/jdy2_modlock.php'; // jdy2: module lock (send)
    $jdy2Lock = $targetCid <= 0 ? null : jdy2_modlock_task($pdo, $cid, $arr);
    if ($jdy2Lock !== null) {
        crontab_cli_feedback(true, '', ['cid' => $cid, 'taskid' => $taskmessage_id, 'sent' => 0, 'skipped_module_locked' => true, 'hint' => jdy2_modlock_say($jdy2Lock)]);
        exit(0);
    }
    $content = isset($arr['content']) ? $arr['content'] : '';
    $auth = crontab_cloud_auth($cid);
    $adminids = [];
    if (intval($cid) > 0) {
        $resolved = crontab_resolve_enterprise_recipients($cid, $arr, $auth);
        if (!empty($resolved['skip_send'])) {
            crontab_cli_feedback(true, '', [
                'cid' => $cid,
                'taskid' => $taskmessage_id,
                'sent' => 0,
                'skipped_filter' => true,
                'matched_instance_count' => $resolved['matched_instance_count'],
                'hint' => $resolved['note'] !== '' ? $resolved['note'] : '筛选未命中，本轮不发',
            ]);
            exit(0);
        }
        $adminids = $resolved['user_ids'];
        if (!empty($adminids)) {
            try {
                $upd = $pdo->prepare('UPDATE taskmessage SET sendmanids = :ids, sendmanopenids = :oids WHERE id = :id');
                $upd->execute([
                    ':ids' => implode(',', $adminids),
                    ':oids' => implode(',', $resolved['openids']),
                    ':id' => $arr['id'],
                ]);
            } catch (PDOException $e) {
            }
        }
    } else {
        $resolved = crontab_resolve_platform_targets($arr, $auth);
        $delivery = crontab_platform_deliver($pdo, $arr, $resolved['targets'], $content, 'cron', $auth, $resolved['errors']);
        $batchId = $delivery['batch_id'];
        $sent += $delivery['sent'];
        $failed += $delivery['failed'];
        $skipped += $delivery['skipped'];
        $successUsers = $delivery['success_users'];
        $targetCompanies = $delivery['target_companies'];
        $failedCompanies = $delivery['failed_companies'];
        if (is_array($delivery['inbox'])) {
            foreach ($delivery['inbox']['errors'] as $err) {
                if (count($failDetails) < 8) {
                    $failDetails[] = $err;
                }
            }
        }
        if (is_array($delivery['weixin']) && empty($delivery['weixin']['ok']) && count($failDetails) < 8) {
            $failDetails[] = ['channel' => 'weixin', 'detail' => $delivery['weixin']['results']];
        }
        continue;
    }

    $sendstyle = crontab_sendstyle_list(isset($arr['sendstyle']) ? $arr['sendstyle'] : '');
    if (in_array('站内信', $sendstyle, true)) {
        foreach ($adminids as $adminid) {
            $adminid = trim((string)$adminid);
            if ($adminid === '') {
                $skipped++;
                continue;
            }
            $one = crontab_send_inbox_one($pdo, $arr, $cid, $adminid, $content);
            if (!empty($one['ok'])) {
                $sent++;
            } else {
                $failed++;
                if (count($failDetails) < 5) {
                    $failDetails[] = [
                        'adminid' => $adminid,
                        'error' => isset($one['error']) ? $one['error'] : 'publish_failed',
                    ];
                }
            }
        }
    }
    if (in_array('微信', $sendstyle, true)) {
        $wx = crontab_send_weixin_enterprise($cid, $arr, $adminids, $content, $auth);
        if (empty($wx['ok'])) {
            $wxFailed++;
            if (count($failDetails) < 8) {
                $failDetails[] = ['channel' => 'weixin', 'detail' => $wx];
            }
        }
    }
}

if (!$found) {
    crontab_cli_feedback(false, 'task_not_found', [
        'cid' => $cid,
        'taskid' => $taskmessage_id,
        'hint' => 'taskmessage 无匹配启用记录（status=启用且 isdel=0）。请确认已启用且 cid 对应库正确',
    ]);
    exit(0);
}

$ok = ($failed === 0 && $wxFailed === 0);
crontab_cli_feedback($ok, $ok ? '' : 'publish_failed', [
    'cid' => $cid,
    'taskid' => $taskmessage_id,
    'sent' => $sent,
    'failed' => $failed,
    'weixin_failed' => $wxFailed,
    'skipped' => $skipped,
    'batch_id' => $batchId,
    'success_users' => $successUsers,
    'target_companies' => $targetCompanies,
    'failed_companies' => $failedCompanies,
    'fail_details' => $failDetails,
    'hint' => $ok
        ? '站内信走 crontab MQTT；微信走 mp.jdyclouds.com 客服消息+模板消息'
        : '部分发布失败。站内信查 mqtt/config.php；微信查 Token、企业公众号配置与 msg_template_id',
]);
exit($ok ? 0 : 1);
