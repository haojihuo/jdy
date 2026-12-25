<?php
/**
 * jdy2 新增文件（XL 第 11 节）：表单 / 系统删除后停用关联的推送任务。
 *
 * 来源：仓库 server/crontab-patches/files/configs/jdy2_formtask.php，由 apply-patches.php 复制。
 *
 * 1. Api.disablecompanyformtasks（上游网关、forms-service 从 2026-11-05 起在调，消息中心 d1c0c7d 里没有这个方法，一直回 500）：
 *      网关删表单 / 删系统：{cid, systemId, columnId, formDeleted: true}，每个被删的表单一次
 *      forms-service 删字段：{cid, systemId, columnId, deletedFieldKeys: [...]}，只停实际用到这些字段的任务
 *      另外接受 {cid, systemId, systemDeleted: true}（不带 columnId）：停这个系统下的全部任务
 *    只给带服务间口令的调用（jdy2_scope.php 里登记为平台服务动作）。返回 {ok: true, disabled: N}，N 是这次从启用改成停用的条数。
 *    可以重复调：已经停用的任务不再计数，但跑批表里的行照样清掉；待发的表单提醒作业改成 skip。
 * 2. sendcompanymessage.php 发送前：任务的系统或表单已经删了就跳过（兜住漏停的任务）。查不清（表不在）就照常发。
 *
 * 系统、栏目和消息任务在同一个企业库里（company-service 的 system_apps、system_columns；按应用分表时是 system_{系统}_columns）。
 */

if (!function_exists('jdy2_formtask_target')) {

/** 任务挂在哪个系统、哪个表单（栏目）上。0 = 没写。@return array{0:int,1:int} */
function jdy2_formtask_target(array $task)
{
    $sets = [$task];
    foreach (['filter_rules', 'filterRules', 'condition'] as $k) {
        if (isset($task[$k]) && $task[$k] !== '') {
            $v = is_array($task[$k]) ? $task[$k] : json_decode((string)$task[$k], true);
            if (is_array($v)) {
                $sets[] = $v;
            }
        }
    }
    if (isset($task['sendtype']) && is_string($task['sendtype']) && ($i = strpos($task['sendtype'], '::__meta=')) !== false) {
        $v = json_decode(urldecode(substr($task['sendtype'], $i + 9)), true);
        if (is_array($v)) {
            $sets[] = $v;
        }
    }
    $sid = 0;
    $col = 0;
    foreach ($sets as $set) {
        foreach (['systemid', 'systemId', 'system_id'] as $k) {
            if ($sid === 0 && isset($set[$k]) && is_numeric($set[$k]) && (int)$set[$k] > 0) {
                $sid = (int)$set[$k];
            }
        }
        foreach (['projectid', 'projectId', 'project_id', 'columnId', 'column_id'] as $k) {
            if ($col === 0 && isset($set[$k]) && is_numeric($set[$k]) && (int)$set[$k] > 0) {
                $col = (int)$set[$k];
            }
        }
    }
    return [$sid, $col];
}

/** 任务有没有用到这些字段：日期字段、提醒条件 / 筛选规则里的字段、按表单控件选的接收人。正文里的占位符不算（删了只是显示为空） */
function jdy2_formtask_uses_fields(array $task, array $keys)
{
    $keys = array_values(array_filter(array_map(function ($k) { return trim((string)$k); }, $keys), 'strlen'));
    if ($keys === []) {
        return false;
    }
    $want = array_fill_keys($keys, true);
    if (isset($task['datefield']) && isset($want[trim((string)$task['datefield'])])) {
        return true;
    }
    if (isset($task['sendmantype']) && $task['sendmantype'] === 'form' && isset($task['sendman'])) {
        foreach (explode(',', (string)$task['sendman']) as $k) {
            if (isset($want[trim($k)])) {
                return true;
            }
        }
    }
    $walk = function ($v) use (&$walk, $want) {
        if (is_array($v)) {
            foreach ($v as $x) {
                if ($walk($x)) {
                    return true;
                }
            }
            return false;
        }
        return is_scalar($v) && isset($want[trim((string)$v)]);
    };
    foreach (['condition', 'filter_rules'] as $k) {
        if (isset($task[$k]) && $task[$k] !== '') {
            $v = json_decode((string)$task[$k], true);
            if (is_array($v) && $walk($v)) {
                return true;
            }
        }
    }
    return false;
}

function jdy2_formtask_table_exists(PDO $pdo, $table)
{
    try {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t');
        $stmt->execute([':t' => $table]);
        return (int)$stmt->fetchColumn() > 0;
    } catch (\Exception $e) {
        return false;
    }
}

/**
 * 任务挂的系统或表单是不是已经删了。true = 确定删了；false = 还在，或者查不清（查不清不拦，照常发）。
 */
function jdy2_formtask_source_gone(PDO $pdo, array $task)
{
    list($sid, $col) = jdy2_formtask_target($task);
    if ($sid <= 0 && $col <= 0) {
        return false;
    }
    try {
        if ($sid > 0 && jdy2_formtask_table_exists($pdo, 'system_apps')) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM system_apps WHERE id = :id');
            $stmt->execute([':id' => $sid]);
            if ((int)$stmt->fetchColumn() === 0) {
                return true;
            }
            // jdy2-close: closed system
            $has = $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'system_apps' AND column_name = 'closed_at'");
            if ((int)$has->fetchColumn() > 0) {
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM system_apps WHERE id = :id AND closed_at IS NOT NULL');
                $stmt->execute([':id' => $sid]);
                if ((int)$stmt->fetchColumn() > 0) {
                    return true;
                }
            }
        }
        if ($col > 0) {
            $tables = $sid > 0 ? ['system_' . $sid . '_columns', 'system_columns'] : ['system_columns'];
            foreach ($tables as $t) {
                if (!jdy2_formtask_table_exists($pdo, $t)) {
                    continue;
                }
                $stmt = $pdo->prepare('SELECT COUNT(*) FROM `' . $t . '` WHERE id = :id AND deleted_at IS NULL');
                $stmt->execute([':id' => $col]);
                return (int)$stmt->fetchColumn() === 0;
            }
        }
    } catch (\Exception $e) {
        return false;
    }
    return false;
}

/**
 * 停用。$company：企业库；$platform：平台库（跑批表 timingtask 在这里）。
 * @param array $req 请求参数（cid、systemId、columnId、formDeleted、systemDeleted、deletedFieldKeys）
 * @return array{ok: bool, error?: string, disabled?: int, matched?: int, task_ids?: int[]}
 */
function jdy2_formtask_disable(PDO $company, PDO $platform, $cid, array $req)
{
    $cid = (int)$cid;
    $sid = (isset($req['systemId']) && is_numeric($req['systemId'])) ? (int)$req['systemId'] : 0;
    $col = (isset($req['columnId']) && is_numeric($req['columnId'])) ? (int)$req['columnId'] : 0;
    $keys = isset($req['deletedFieldKeys']) && is_array($req['deletedFieldKeys']) ? $req['deletedFieldKeys'] : [];
    $keys = array_values(array_filter(array_map(function ($k) { return is_scalar($k) ? trim((string)$k) : ''; }, $keys), 'strlen'));
    $formDeleted = !empty($req['formDeleted']) && $req['formDeleted'] !== 'false';
    $systemDeleted = !empty($req['systemDeleted']) && $req['systemDeleted'] !== 'false';
    if ($cid <= 0 || $sid <= 0) {
        return ['ok' => false, 'error' => 'invalid_params'];
    }
    if ($col > 0 && !$formDeleted && $keys === []) {
        return ['ok' => false, 'error' => 'invalid_params']; // 只说了是哪张表，没说删了什么：不猜
    }
    if ($col <= 0 && !$systemDeleted) {
        return ['ok' => false, 'error' => 'invalid_params'];
    }
    if (!jdy2_formtask_table_exists($company, 'taskmessage')) {
        return ['ok' => true, 'disabled' => 0, 'matched' => 0, 'task_ids' => []]; // 这家企业没建过推送任务
    }

    $rows = $company->query("SELECT * FROM taskmessage WHERE isdel = '0' OR isdel IS NULL")->fetchAll(PDO::FETCH_ASSOC);
    $ids = [];
    $enabled = [];
    foreach ($rows as $row) {
        list($tsid, $tcol) = jdy2_formtask_target($row);
        if ($tsid !== $sid) {
            continue;
        }
        if ($col > 0) {
            if ($tcol !== $col) {
                continue;
            }
            if (!$formDeleted && !jdy2_formtask_uses_fields($row, $keys)) {
                continue;
            }
        }
        $ids[] = (int)$row['id'];
        if (isset($row['status']) && $row['status'] === '启用') {
            $enabled[] = (int)$row['id'];
        }
    }
    if ($ids === []) {
        return ['ok' => true, 'disabled' => 0, 'matched' => 0, 'task_ids' => []];
    }
    if ($enabled !== []) {
        $company->exec("UPDATE taskmessage SET status = '停用' WHERE id IN (" . implode(',', $enabled) . ")");
    }
    if (jdy2_formtask_table_exists($company, 'taskmessagejob')) {
        $company->exec("UPDATE taskmessagejob SET status = 'skip' WHERE status = 'pending' AND taskmessage_id IN ('" . implode("','", $ids) . "')");
    }
    if (jdy2_formtask_table_exists($platform, 'timingtask')) {
        $stmt = $platform->prepare("DELETE FROM timingtask WHERE t_cid = :cid AND t_platform = 'crontab' AND t_taskid IN ('" . implode("','", $ids) . "')");
        $stmt->execute([':cid' => (string)$cid]);
    }
    return ['ok' => true, 'disabled' => count($enabled), 'matched' => count($ids), 'task_ids' => $ids];
}

} // function_exists
