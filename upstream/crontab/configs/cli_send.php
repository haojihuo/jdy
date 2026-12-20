<?php
/**
 * 到点发送：站内信（本仓 MQTT + 收件箱）与微信（newcube 客服/模板）。
 */

if (!function_exists('crontab_php_bin')) {
    require __DIR__ . '/cli_pdo.php';
}
if (!function_exists('crontab_cloud_auth')) {
    require __DIR__ . '/cli_cloud.php';
}
if (!function_exists('crontab_inbox_insert')) {
    require __DIR__ . '/cli_inbox.php';
}
if (!function_exists('crontab_weixin_send_company')) {
    require __DIR__ . '/cli_weixin.php';
}

function crontab_sendstyle_list($raw)
{
    if (is_array($raw)) {
        return $raw;
    }
    $list = [];
    foreach (explode(',', (string)$raw) as $v) {
        $v = trim($v);
        if ($v !== '') {
            $list[] = $v;
        }
    }
    return $list;
}

function crontab_task_inbox_meta(array $task, $cid, $adminid, $content, $viewCid = null)
{
    $cid = intval($cid);
    if ($viewCid === null) {
        $viewCid = $cid > 0 ? $cid : 0;
    } else {
        $viewCid = intval($viewCid);
    }
    $origin = $cid > 0 ? 'company' : 'platform';
    $grade = isset($task['sendgrade']) ? $task['sendgrade'] : (isset($task['level']) ? $task['level'] : '');
    $confirm = isset($task['confirm']) ? $task['confirm'] : '';
    $image = isset($task['image']) ? (string)$task['image'] : '';
    if ($image !== '' && strpos($image, 'http') !== 0) {
        $image = 'https://cloud.ddjfb-jdy.com/crontab/' . ltrim($image, '/');
    }
    $types = isset($task['types']) ? (string)$task['types'] : 'system';
    if ($types === '' || $types === 'push' || $types === 'auto' || $types === 'form' || $types === 'data') {
        $types = 'system';
    }
    return [
        'taskmessage_id' => isset($task['id']) ? (string)$task['id'] : '',
        'adminid' => (string)$adminid,
        'title' => isset($task['title']) ? (string)$task['title'] : '',
        'content' => (string)$content,
        'type' => $types,
        'source' => $origin === 'platform' ? '平台推送' : '企业推送',
        'origin' => $origin,
        'level' => crontab_inbox_level($grade),
        'imageUrl' => $image,
        'actionUrl' => isset($task['sendurl']) ? (string)$task['sendurl'] : '',
        'needConfirm' => crontab_inbox_need_confirm($confirm),
        'cid' => $cid,
        'viewCid' => $viewCid,
    ];
}

/**
 * 先落库再 MQTT，payload.id = {cid}_{recordid}
 * @return array{ok: bool, id?: string, error?: string}
 */
function crontab_send_inbox_one(PDO $pdo, array $task, $cid, $adminid, $content, $viewCid = null)
{
    $adminid = trim((string)$adminid);
    if ($adminid === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $adminid)) {
        return ['ok' => false, 'error' => 'invalid_adminid'];
    }
    $meta = crontab_task_inbox_meta($task, $cid, $adminid, $content, $viewCid);
    try {
        $recordid = crontab_inbox_insert($pdo, $meta);
    } catch (PDOException $e) {
        return ['ok' => false, 'phase' => 'insert_inbox', 'error' => $e->getMessage()];
    }
    $publicId = crontab_inbox_public_id($cid, $recordid);
    $payload = [
        'id' => $publicId,
        'title' => $meta['title'],
        'content' => $meta['content'],
        'type' => $meta['type'],
        'source' => $meta['source'],
        'origin' => $meta['origin'],
        'level' => $meta['level'],
        'imageUrl' => $meta['imageUrl'],
        'needConfirm' => $meta['needConfirm'],
        'sendTime' => date('Y-m-d H:i:s'),
        'actionUrl' => $meta['actionUrl'],
        'cid' => intval($cid),
        'viewCid' => intval($meta['viewCid']),
        'taskMessageId' => $meta['taskmessage_id'],
        'read' => false,
        'confirmed' => false,
    ];
    $phpbin = crontab_php_bin();
    $publish = dirname(__DIR__) . '/mqtt/publish.php';
    $cmd = $phpbin . ' ' . escapeshellarg($publish) . ' '
        . escapeshellarg($meta['taskmessage_id']) . ' '
        . escapeshellarg((string)$cid) . ' '
        . escapeshellarg($adminid) . ' '
        . escapeshellarg(json_encode($payload, JSON_UNESCAPED_UNICODE)) . ' '
        . escapeshellarg('skip_db');
    $output = [];
    $code = 0;
    exec($cmd . ' 2>&1', $output, $code);
    if ($code !== 0) {
        return [
            'ok' => false,
            'id' => $publicId,
            'phase' => 'mqtt_publish',
            'error' => implode("\n", $output),
            'exit' => $code,
        ];
    }
    return ['ok' => true, 'id' => $publicId];
}

function crontab_send_weixin_enterprise($cid, array $task, array $userIds, $content, $authorization)
{
    $cid = intval($cid);
    if ($cid <= 0) {
        return ['ok' => true, 'skipped' => true];
    }
    $members = crontab_cloud_getmembers($cid, $authorization);
    $map = crontab_weixin_openid_map($members);
    $openids = crontab_weixin_openids_for_users($userIds, $map);
    $stored = isset($task['sendmanopenids']) ? (string)$task['sendmanopenids'] : '';
    if (empty($openids) && $stored !== '') {
        foreach (explode(',', $stored) as $oid) {
            $oid = trim($oid);
            if ($oid !== '') {
                $openids[] = $oid;
            }
        }
        $openids = array_values(array_unique($openids));
    }
    $title = isset($task['title']) ? (string)$task['title'] : '';
    $link = isset($task['sendurl']) ? (string)$task['sendurl'] : '';
    $image = isset($task['image']) ? (string)$task['image'] : '';
    return crontab_weixin_send_company($cid, $authorization, $title, $content, $openids, $link, $image);
}
