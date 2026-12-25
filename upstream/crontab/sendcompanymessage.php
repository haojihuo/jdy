#!/usr/bin/php
<?php
/**
 * 企业端站内信执行入口
 * cron：php sendcompanymessage.php {cid} {taskmessage_id} [job_id] 2>&1 | php addcrontabrecord.php …
 * 表单日期提醒（types=form）带 job_id，正文与接收人取自 taskmessagejob
 */
error_reporting(E_ALL & ~E_NOTICE);

require __DIR__ . '/configs/cli_pdo.php';
require __DIR__ . '/configs/cli_cloud.php';
require __DIR__ . '/configs/cli_filter.php';
require __DIR__ . '/configs/cli_send.php';
require_once __DIR__ . '/configs/jdy2_billing.php'; // jdy2-billing: load (cli)

$cid = isset($argv[1]) ? $argv[1] : '';
$taskmessage_id = isset($argv[2]) ? $argv[2] : '';
$jobid = (isset($argv[3]) && is_numeric($argv[3])) ? intval($argv[3]) : 0;
if (!is_numeric($cid) || !is_numeric($taskmessage_id)) {
    crontab_cli_feedback(false, 'invalid_params', [
        'usage' => 'sendcompanymessage.php {cid} {taskmessage_id} [job_id]',
        'hint' => 'cid 须 > 0；taskmessage_id 须为数字。表单日期提醒会带第 3 参 job_id。cron 由 updateCrontabFiles 生成，勿把 adminid 当作第 2 个参数',
    ]);
    exit(1);
}

try {
    $pdo = crontab_pdo($cid);
} catch (PDOException $e) {
    crontab_cli_feedback(false, 'pdo_exception', [
        'detail' => $e->getMessage(),
        'hint' => intval($cid) > 0
            ? ('检查 configs/db.php 的 company 连接及库 company_' . intval($cid))
            : '检查 configs/db.php 平台库 crontab 连接',
    ]);
    exit(1);
}

require_once __DIR__ . '/configs/jdy2_guard.php'; // jdy2-audit: Z-124 send once
if (!jdy2_send_once('sendcompanymessage', $cid, $taskmessage_id, $jobid)) {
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

while ($arr = $stmt->fetch()) {
    $found = true;
    $job = null;
    require_once __DIR__ . '/configs/jdy2_hold.php'; // jdy2-audit: company frozen skip
    if (jdy2_company_hold($cid)) {
        if ($jobid > 0) {
            try {
                $pdo->prepare("UPDATE taskmessagejob SET status = 'skip' WHERE job_id = :jid AND status = 'pending'")->execute([':jid' => $jobid]);
            } catch (PDOException $e) {
            }
        }
        crontab_cli_feedback(true, '', [
            'cid' => $cid,
            'taskid' => $taskmessage_id,
            'job_id' => $jobid,
            'sent' => 0,
            'skipped_company_frozen' => true,
            'hint' => '企业已冻结，本轮不发，也不补发',
        ]);
        exit(0);
    }
    require_once __DIR__ . '/configs/jdy2_modlock.php'; // jdy2: module lock (send)
    $jdy2Lock = jdy2_modlock_task($pdo, $cid, $arr);
    if ($jdy2Lock !== null) {
        if ($jobid > 0 && $jdy2Lock['state'] !== 'UNKNOWN') {
            try {
                $pdo->prepare("UPDATE taskmessagejob SET status = 'skip' WHERE job_id = :jid AND status = 'pending'")->execute([':jid' => $jobid]);
            } catch (PDOException $e) {
            }
        }
        crontab_cli_feedback(true, '', ['cid' => $cid, 'taskid' => $taskmessage_id, 'job_id' => $jobid, 'sent' => 0, 'skipped_module_locked' => true, 'hint' => jdy2_modlock_say($jdy2Lock)]);
        exit(0);
    }
    require_once __DIR__ . '/configs/jdy2_formtask.php'; // jdy2-audit: XL deleted form skip
    if (jdy2_formtask_source_gone($pdo, $arr)) {
        if ($jobid > 0) {
            try {
                $pdo->prepare("UPDATE taskmessagejob SET status = 'skip' WHERE job_id = :jid AND status = 'pending'")->execute([':jid' => $jobid]);
            } catch (PDOException $e) {
            }
        }
        crontab_cli_feedback(true, '', [
            'cid' => $cid,
            'taskid' => $taskmessage_id,
            'job_id' => $jobid,
            'sent' => 0,
            'skipped_source_deleted' => true,
            'hint' => '任务关联的系统或表单已删除，本轮不发',
        ]);
        exit(0);
    }
    if ($jobid > 0) {
        try {
            $jobStmt = $pdo->prepare('SELECT * FROM taskmessagejob WHERE job_id = :jid AND taskmessage_id = :tid LIMIT 1');
            $jobStmt->execute([':jid' => $jobid, ':tid' => $taskmessage_id]);
            $jobRow = $jobStmt->fetch();
            if (is_array($jobRow)) {
                $job = $jobRow;
                require_once __DIR__ . '/configs/jdy2_repeat.php'; // jdy2-audit: form job year
                if (!jdy2_form_job_due(isset($job['fire_at']) ? $job['fire_at'] : '', time())) {
                    crontab_cli_feedback(true, '', [
                        'cid' => $cid,
                        'taskid' => $taskmessage_id,
                        'job_id' => $jobid,
                        'sent' => 0,
                        'fire_at' => $job['fire_at'],
                        'hint' => '还没到这条作业的日期（cron 不带年份），本次跳过',
                    ]);
                    exit(0);
                }
                $jobStatus = isset($job['status']) ? $job['status'] : '';
                if ($jobStatus === 'sent' || $jobStatus === 'skip') {
                    crontab_cli_feedback(true, '', [
                        'cid' => $cid,
                        'taskid' => $taskmessage_id,
                        'job_id' => $jobid,
                        'status' => $jobStatus,
                        'hint' => $jobStatus === 'skip' ? '作业已作废，跳过' : '作业已发送，跳过',
                    ]);
                    exit(0);
                }
            } else {
                crontab_cli_feedback(false, 'job_not_found', [
                    'cid' => $cid,
                    'taskid' => $taskmessage_id,
                    'job_id' => $jobid,
                    'hint' => 'taskmessagejob 无此 job_id，或与 taskmessage_id 不匹配',
                ]);
                exit(1);
            }
        } catch (PDOException $e) {
            crontab_cli_feedback(false, 'pdo_exception', [
                'detail' => $e->getMessage(),
                'hint' => '读取 taskmessagejob 失败，检查企业库表是否已创建',
            ]);
            exit(1);
        }
    }
    $msgTypes = isset($arr['types']) ? $arr['types'] : '';
    if ($msgTypes === 'form' && $jobid <= 0) {
        crontab_cli_feedback(false, 'job_required', [
            'cid' => $cid,
            'taskid' => $taskmessage_id,
            'hint' => 'types=form 须带 job_id：sendcompanymessage.php {cid} {taskid} {job_id}',
        ]);
        exit(1);
    }
    $content = ($job && isset($job['content']) && $job['content'] !== '')
        ? $job['content']
        : (isset($arr['content']) ? $arr['content'] : '');
    $auth = crontab_cloud_auth($cid);
    $adminids = [];
    $openids = [];
    if ($job && isset($job['sendmanids']) && $job['sendmanids'] !== '') {
        $adminids = crontab_parse_member_ids($job['sendmanids']);
    } else {
        $resolved = crontab_resolve_enterprise_recipients($cid, $arr, $auth);
        if (!empty($resolved['skip_send'])) {
            crontab_cli_feedback(true, '', [
                'cid' => $cid,
                'taskid' => $taskmessage_id,
                'job_id' => $jobid,
                'sent' => 0,
                'skipped_filter' => true,
                'matched_instance_count' => $resolved['matched_instance_count'],
                'hint' => $resolved['note'] !== '' ? $resolved['note'] : '筛选未命中，本轮不发',
            ]);
            exit(0);
        }
        $adminids = $resolved['user_ids'];
        $openids = $resolved['openids'];
        if (!empty($adminids)) {
            try {
                $upd = $pdo->prepare('UPDATE taskmessage SET sendmanids = :ids, sendmanopenids = :oids WHERE id = :id');
                $upd->execute([
                    ':ids' => implode(',', $adminids),
                    ':oids' => implode(',', $openids),
                    ':id' => $arr['id'],
                ]);
            } catch (PDOException $e) {
            }
        }
    }
    if (empty($adminids)) {
        $adminids = crontab_parse_member_ids(isset($arr['sendmanids']) ? $arr['sendmanids'] : '');
    }
    $jdy2Billing = jdy2_billing_consume($cid, 'messages', count($adminids), jdy2_billing_cron_key($cid, $taskmessage_id, $jobid), 0, ['ref_type' => 'taskmessage', 'ref_id' => (string)$taskmessage_id]); // jdy2-billing: messages (cron)
    if ($jdy2Billing !== null) {
        crontab_cli_feedback(false, 'billing_denied', [
            'cid' => $cid,
            'taskid' => $taskmessage_id,
            'job_id' => $jobid,
            'billing' => $jdy2Billing['body'],
            'hint' => '本月消息条数已用完（或余额不足），本轮不发',
        ]);
        exit(1);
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
if ($ok && $jobid > 0 && $sent > 0) {
    try {
        $upd = $pdo->prepare("UPDATE taskmessagejob SET status = 'sent' WHERE job_id = :jid");
        $upd->execute([':jid' => $jobid]);
        $platform = crontab_pdo(0);
        if ($platform instanceof PDO) {
            crontab_consume_form_job($platform, $cid, $taskmessage_id, $jobid);
        }
    } catch (PDOException $e) {
    }
}
crontab_cli_feedback($ok, $ok ? '' : 'publish_failed', [
    'cid' => $cid,
    'taskid' => $taskmessage_id,
    'job_id' => $jobid,
    'sent' => $sent,
    'failed' => $failed,
    'weixin_failed' => $wxFailed,
    'skipped' => $skipped,
    'fail_details' => $failDetails,
    'hint' => $ok
        ? '站内信走 crontab MQTT 并写入收件箱；微信走 newcube 客服消息+模板消息'
        : '部分发布失败。站内信查 Broker；微信查 Token 与公众号配置',
]);
exit($ok ? 0 : 1);
