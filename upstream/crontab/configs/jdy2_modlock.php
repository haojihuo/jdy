<?php

/**
 * 应用功能拆开卖（契约 product/80 §7）：这条消息任务所属的功能买没买。没买、已到期都不发，也启用不了。
 * 锁定清单和消息任务在同一个企业库（company-service 建的 jdy2_module_locks），直接查。没有这张表 = 这家企业没有拆开卖的应用。
 * 读库出错：这家企业从来没锁过东西的照常发；锁过的，10 分钟内刚确认过没锁的放行，其余不发。
 */
require_once __DIR__ . '/jdy2_billing.php';

/** 锁着返回 ['name' => 功能名, 'state' => LOCKED|READONLY]，没锁返回 null */
function jdy2_modlock_task(PDO $pdo, $cid, array $task)
{
    $id = isset($task['id']) ? intval($task['id']) : 0;
    $col = isset($task['projectid']) ? intval($task['projectid']) : 0;
    $file = jdy2_billing_runtime('modlock-' . intval($cid) . '.json');
    $seen = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    $seen = is_array($seen) ? $seen : [];
    try {
        $stmt = $pdo->query("SELECT kind, object_id, module_name, state FROM jdy2_module_locks WHERE enforced = 1 AND kind IN ('message', 'column')");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        $code = isset($e->errorInfo[1]) ? intval($e->errorInfo[1]) : 0;
        if ($code === 1146) {
            return null;
        }
        error_log('jdy2 modlock: 读锁定清单出错 cid=' . intval($cid) . ' code=' . $code);
        if (empty($seen) || (isset($seen[$id]) && intval($seen[$id]) > time() - 600)) {
            return null;
        }
        return ['name' => '这项功能', 'state' => 'UNKNOWN'];
    }
    foreach ($rows as $r) {
        $hit = $r['kind'] === 'message' ? intval($r['object_id']) === $id : ($col > 0 && intval($r['object_id']) === $col);
        if ($hit && $id > 0) {
            return ['name' => '「' . $r['module_name'] . '」', 'state' => $r['state']];
        }
    }
    if (empty($rows) && is_file($file)) {
        @unlink($file);
    }
    if (!empty($rows) && $id > 0 && (!isset($seen[$id]) || intval($seen[$id]) < time() - 60)) {
        $seen = array_filter($seen, function ($t) { return intval($t) > time() - 600; });
        $seen[$id] = time();
        @file_put_contents($file, json_encode($seen), LOCK_EX);
    }
    return null;
}

function jdy2_modlock_say(array $lock)
{
    if ($lock['state'] === 'READONLY') {
        return $lock['name'] . '已到期，只能查看和导出，消息暂时不发';
    }
    return $lock['state'] === 'UNKNOWN' ? '暂时查不到功能有没有开通，请稍后再试' : $lock['name'] . '还没有开通，开通后会自动恢复';
}
