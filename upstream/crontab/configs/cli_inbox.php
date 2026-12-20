<?php
/**
 * 用户站内信收件箱：发送快照 + 列表/角标/已读/确认。
 * id 格式：{cid}_{recordid}，与 MQTT payload 同一主键。
 */

function crontab_inbox_need_confirm($confirm)
{
    $v = trim((string)$confirm);
    if ($v === '') {
        return false;
    }
    $lower = function_exists('mb_strtolower') ? mb_strtolower($v, 'UTF-8') : strtolower($v);
    $exactNo = ['0', 'none', 'no', 'false', '不需要', '不确认', '无需确认', '不要求确认', '不需要确认'];
    if (in_array($lower, $exactNo, true)) {
        return false;
    }
    $phrases = ['不要求确认', '无需确认', '不需要确认'];
    foreach ($phrases as $phrase) {
        $hit = function_exists('mb_strpos') ? mb_strpos($v, $phrase) : strpos($v, $phrase);
        if ($hit !== false) {
            return false;
        }
    }
    return true;
}

function crontab_inbox_level($grade)
{
    $g = strtolower(trim((string)$grade));
    if (in_array($g, ['urgent', '紧急', 'high'], true) || $g === 'important' || $g === '重要') {
        if ($g === 'urgent' || $g === '紧急') {
            return 'urgent';
        }
        return 'important';
    }
    if ($g === 'high') {
        return 'important';
    }
    return 'normal';
}

function crontab_inbox_ensure_columns(PDO $pdo)
{
    static $done = [];
    $key = spl_object_hash($pdo);
    if (isset($done[$key])) {
        return;
    }
    require_once __DIR__ . '/jdy2_guard.php'; // jdy2-audit: Z-190 schema check throttle
    if (jdy2_schema_fresh_pdo($pdo, 'inbox_columns')) {
        $done[$key] = true;
        return;
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS taskmessagesendrecord(
        `recordid` int(11) NOT NULL AUTO_INCREMENT,
        `taskmessage_id` varchar(100) DEFAULT NULL,
        `adminid` varchar(100) DEFAULT NULL,
        `used` varchar(100) DEFAULT '0',
        `usedtime` datetime DEFAULT NULL,
        `confirmend` varchar(100) DEFAULT '0',
        `confirmendtime` datetime DEFAULT NULL,
        `timer` datetime DEFAULT NULL,
        `isdel` varchar(100) DEFAULT '0',
        PRIMARY KEY (`recordid`),
        KEY `taskmessage_id` (`taskmessage_id`),
        KEY `adminid` (`adminid`),
        KEY `timer` (`timer`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $stmt = $pdo->query('SHOW COLUMNS FROM taskmessagesendrecord');
    $cols = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (isset($c['Field'])) {
            $cols[] = $c['Field'];
        }
    }
    $alters = [
        'title' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `title` varchar(255) DEFAULT NULL COMMENT '标题快照' AFTER `adminid`",
        'content' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `content` text DEFAULT NULL COMMENT '正文快照' AFTER `title`",
        'msgtype' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `msgtype` varchar(100) DEFAULT NULL COMMENT '类型快照' AFTER `content`",
        'source' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `source` varchar(100) DEFAULT NULL COMMENT '来源文案' AFTER `msgtype`",
        'origin' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `origin` varchar(32) DEFAULT NULL COMMENT 'platform/company' AFTER `source`",
        'level' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `level` varchar(32) DEFAULT NULL COMMENT '级别' AFTER `origin`",
        'imageurl' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `imageurl` text DEFAULT NULL COMMENT '配图' AFTER `level`",
        'actionurl' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `actionurl` text DEFAULT NULL COMMENT '跳转' AFTER `imageurl`",
        'needconfirm' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `needconfirm` varchar(8) DEFAULT '0' COMMENT '是否需确认' AFTER `actionurl`",
        'cid' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `cid` varchar(32) DEFAULT '0' COMMENT '企业ID' AFTER `needconfirm`",
        'viewcid' => "ALTER TABLE taskmessagesendrecord ADD COLUMN `viewcid` varchar(32) DEFAULT '0' COMMENT '可见企业ID，0表示按任务企业范围' AFTER `cid`",
    ];
    $alterErrors = [];
    foreach ($alters as $name => $sql) {
        if (in_array($name, $cols, true)) {
            continue;
        }
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            $alterErrors[$name] = $e->getMessage();
        }
    }

    $stmt = $pdo->query('SHOW COLUMNS FROM taskmessagesendrecord');
    $cols = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
        if (isset($c['Field'])) {
            $cols[] = $c['Field'];
        }
    }
    $required = array_merge(
        ['recordid', 'taskmessage_id', 'adminid', 'timer', 'isdel'],
        array_keys($alters)
    );
    $missing = array_values(array_diff($required, $cols));
    if (!empty($missing)) {
        $detail = 'taskmessagesendrecord 缺少字段: ' . implode(', ', $missing);
        if (!empty($alterErrors)) {
            $detail .= '; ALTER 失败: ' . json_encode($alterErrors, JSON_UNESCAPED_UNICODE);
        }
        throw new PDOException($detail);
    }
    $done[$key] = true;
}

function crontab_inbox_public_id($cid, $recordid)
{
    return intval($cid) . '_' . intval($recordid);
}

function crontab_inbox_parse_id($id)
{
    $id = trim((string)$id);
    if (preg_match('/^(\d+)_(\d+)$/', $id, $m)) {
        return ['cid' => intval($m[1]), 'recordid' => intval($m[2])];
    }
    if (is_numeric($id)) {
        return ['cid' => null, 'recordid' => intval($id)];
    }
    return null;
}

function crontab_inbox_row_to_item(array $row, $cid)
{
    $read = (isset($row['used']) && (string)$row['used'] === '1');
    $confirmed = (isset($row['confirmend']) && (string)$row['confirmend'] === '1');
    $origin = isset($row['origin']) && $row['origin'] !== '' ? (string)$row['origin'] : (intval($cid) > 0 ? 'company' : 'platform');
    $title = isset($row['title']) && $row['title'] !== '' ? (string)$row['title'] : (isset($row['task_title']) ? (string)$row['task_title'] : '');
    $content = isset($row['content']) && $row['content'] !== '' ? (string)$row['content'] : (isset($row['task_content']) ? (string)$row['task_content'] : '');
    $type = isset($row['msgtype']) && $row['msgtype'] !== '' ? (string)$row['msgtype'] : (isset($row['types']) && $row['types'] !== '' ? (string)$row['types'] : 'system');
    $level = isset($row['level']) && $row['level'] !== '' ? (string)$row['level'] : crontab_inbox_level(isset($row['sendgrade']) ? $row['sendgrade'] : '');
    $source = isset($row['source']) && $row['source'] !== '' ? (string)$row['source'] : ($origin === 'platform' ? '平台推送' : '企业推送');
    $image = isset($row['imageurl']) && $row['imageurl'] !== '' ? (string)$row['imageurl'] : (isset($row['image']) ? (string)$row['image'] : '');
    $action = isset($row['actionurl']) && $row['actionurl'] !== '' ? (string)$row['actionurl'] : (isset($row['sendurl']) ? (string)$row['sendurl'] : '');
    $confirm = (isset($row['confirm']) && $row['confirm'] !== null) ? (string)$row['confirm'] : '';
    if ($confirm !== '') {
        $need = crontab_inbox_need_confirm($confirm);
    } elseif (isset($row['needconfirm']) && $row['needconfirm'] !== '' && $row['needconfirm'] !== null) {
        $need = ((string)$row['needconfirm'] === '1');
    } else {
        $need = false;
    }
    $viewCid = (isset($row['viewcid']) && $row['viewcid'] !== '' && $row['viewcid'] !== null) ? intval($row['viewcid']) : 0;
    if ($viewCid <= 0 && intval($cid) === 0 && isset($row['cid']) && intval($row['cid']) > 0) {
        $viewCid = intval($row['cid']);
    }
    return [
        'id' => crontab_inbox_public_id($cid, isset($row['recordid']) ? $row['recordid'] : 0),
        'title' => $title,
        'content' => $content,
        'type' => $type,
        'source' => $source,
        'origin' => $origin,
        'level' => $level,
        'imageUrl' => $image,
        'sendTime' => isset($row['timer']) ? (string)$row['timer'] : '',
        'actionUrl' => $action,
        'needConfirm' => $need,
        'confirm' => $confirm,
        'read' => $read,
        'confirmed' => $confirmed,
        'taskMessageId' => isset($row['taskmessage_id']) ? (string)$row['taskmessage_id'] : '',
        'cid' => intval($cid),
        'viewCid' => $viewCid,
        '_sendcompany' => isset($row['sendcompany']) ? (string)$row['sendcompany'] : '',
        '_sendcompanyids' => isset($row['sendcompanyids']) ? (string)$row['sendcompanyids'] : '',
    ];
}

function crontab_inbox_settled(array $item)
{
    return !empty($item['read']) && (empty($item['needConfirm']) || !empty($item['confirmed']));
}

function crontab_inbox_fetch(PDO $pdo, $adminid, $cid)
{
    crontab_inbox_ensure_columns($pdo);
    $base = 'SELECT r.*, t.title AS task_title, t.content AS task_content, t.sendgrade, t.types, t.confirm, t.image, t.sendurl';
    $tail = " FROM taskmessagesendrecord r
        LEFT JOIN taskmessage t ON t.id = r.taskmessage_id
        WHERE r.adminid = :adminid AND (r.isdel = '0' OR r.isdel IS NULL OR r.isdel = 0)
        ORDER BY r.timer DESC, r.recordid DESC
        LIMIT 2000";
    $sqls = [$base . $tail];
    if (intval($cid) === 0) {
        array_unshift($sqls, $base . ', t.sendcompany, t.sendcompanyids' . $tail);
    }
    $rows = null;
    $last = null;
    foreach ($sqls as $sql) {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':adminid' => (string)$adminid]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            break;
        } catch (PDOException $e) {
            $last = $e;
        }
    }
    if ($rows === null) {
        throw $last instanceof PDOException ? $last : new PDOException('inbox_fetch_failed');
    }
    $items = [];
    foreach ($rows as $row) {
        $items[] = crontab_inbox_row_to_item($row, $cid);
    }
    return $items;
}

function crontab_inbox_company_ids(array $item)
{
    $raw = isset($item['_sendcompanyids']) ? trim((string)$item['_sendcompanyids']) : '';
    if ($raw === '' || $raw === '0' || strtolower($raw) === 'all') {
        return [];
    }
    $ids = [];
    foreach (explode(',', $raw) as $id) {
        $id = trim($id);
        if ($id !== '' && $id !== '0' && ctype_digit($id)) {
            $ids[] = $id;
        }
    }
    return array_values(array_unique($ids));
}

function crontab_inbox_visible_to_company(array $item, $cid)
{
    $cid = intval($cid);
    $storage = isset($item['cid']) ? intval($item['cid']) : 0;
    if ($storage > 0) {
        return $storage === $cid;
    }
    $view = isset($item['viewCid']) ? intval($item['viewCid']) : 0;
    if ($view > 0) {
        return $view === $cid;
    }
    $scope = isset($item['_sendcompany']) ? trim((string)$item['_sendcompany']) : '';
    if ($scope === 'all' || $scope === '全部企业') {
        return true;
    }
    $ids = crontab_inbox_company_ids($item);
    if (empty($ids)) {
        return true;
    }
    return in_array((string)$cid, $ids, true);
}

function crontab_inbox_for_company(array $items, $cid)
{
    $cid = intval($cid);
    $out = [];
    foreach ($items as $item) {
        if ($cid > 0 && !crontab_inbox_visible_to_company($item, $cid)) {
            continue;
        }
        unset($item['_sendcompany'], $item['_sendcompanyids']);
        $out[] = $item;
    }
    return $out;
}

function crontab_inbox_filter(array $items, array $q)
{
    $origin = isset($q['origin']) ? trim((string)$q['origin']) : 'all';
    $attention = isset($q['attention']) ? trim((string)$q['attention']) : 'all';
    $days = isset($q['days']) && is_numeric($q['days']) ? intval($q['days']) : 0;
    $keyword = isset($q['keyword']) ? trim((string)$q['keyword']) : '';
    $from = null;
    if ($days > 0) {
        $from = time() - $days * 86400;
    }
    $out = [];
    foreach ($items as $item) {
        if ($origin === 'platform' && $item['origin'] !== 'platform') {
            continue;
        }
        if ($origin === 'company' && $item['origin'] !== 'company') {
            continue;
        }
        if ($attention === 'unread_only' && !empty($item['read'])) {
            continue;
        }
        if ($attention === 'unsettled' && crontab_inbox_settled($item)) {
            continue;
        }
        if ($attention === 'pending_confirm' && (empty($item['needConfirm']) || !empty($item['confirmed']))) {
            continue;
        }
        if ($from !== null) {
            $ts = strtotime((string)$item['sendTime']);
            if ($ts === false || $ts < $from) {
                continue;
            }
        }
        if ($keyword !== '') {
            $hay = $item['title'] . ' ' . $item['content'];
            if (mb_stripos($hay, $keyword) === false) {
                continue;
            }
        }
        $out[] = $item;
    }
    return $out;
}

function crontab_inbox_badge(array $items)
{
    $attention = 0;
    $pendingConfirm = 0;
    $unreadOnly = 0;
    foreach ($items as $item) {
        $unread = empty($item['read']);
        $pending = !empty($item['needConfirm']) && empty($item['confirmed']);
        if ($unread) {
            $unreadOnly++;
        }
        if ($pending) {
            $pendingConfirm++;
        }
        if ($unread || $pending) {
            $attention++;
        }
    }
    return [
        'attention' => $attention,
        'pendingConfirm' => $pendingConfirm,
        'unreadOnly' => $unreadOnly,
    ];
}

function crontab_inbox_sent_today(PDO $pdo, $taskId, $companyId, $adminid)
{
    crontab_inbox_ensure_columns($pdo);
    $stmt = $pdo->prepare("SELECT recordid FROM taskmessagesendrecord
        WHERE taskmessage_id = :tid AND adminid = :adminid AND viewcid = :cid
        AND timer >= :start AND timer < :end
        AND (isdel = '0' OR isdel IS NULL OR isdel = 0)
        LIMIT 1");
    $stmt->execute([
        ':tid' => (string)$taskId,
        ':adminid' => (string)$adminid,
        ':cid' => (string)intval($companyId),
        ':start' => date('Y-m-d 00:00:00'),
        ':end' => date('Y-m-d 00:00:00', strtotime('+1 day')),
    ]);
    return $stmt->fetchColumn() !== false;
}

function crontab_inbox_insert(PDO $pdo, array $meta)
{
    crontab_inbox_ensure_columns($pdo);
    $stmt = $pdo->prepare('INSERT INTO taskmessagesendrecord SET
        taskmessage_id = :tid,
        adminid = :adminid,
        title = :title,
        content = :content,
        msgtype = :msgtype,
        source = :source,
        origin = :origin,
        level = :level,
        imageurl = :imageurl,
        actionurl = :actionurl,
        needconfirm = :needconfirm,
        cid = :cid,
        viewcid = :viewcid,
        timer = :timer');
    $stmt->execute([
        ':tid' => isset($meta['taskmessage_id']) ? (string)$meta['taskmessage_id'] : '',
        ':adminid' => isset($meta['adminid']) ? (string)$meta['adminid'] : '',
        ':title' => isset($meta['title']) ? (string)$meta['title'] : '',
        ':content' => isset($meta['content']) ? (string)$meta['content'] : '',
        ':msgtype' => isset($meta['type']) ? (string)$meta['type'] : 'system',
        ':source' => isset($meta['source']) ? (string)$meta['source'] : '',
        ':origin' => isset($meta['origin']) ? (string)$meta['origin'] : 'platform',
        ':level' => isset($meta['level']) ? (string)$meta['level'] : 'normal',
        ':imageurl' => isset($meta['imageUrl']) ? (string)$meta['imageUrl'] : '',
        ':actionurl' => isset($meta['actionUrl']) ? (string)$meta['actionUrl'] : '',
        ':needconfirm' => !empty($meta['needConfirm']) ? '1' : '0',
        ':cid' => isset($meta['cid']) ? (string)$meta['cid'] : '0',
        ':viewcid' => isset($meta['viewCid']) ? (string)intval($meta['viewCid']) : '0',
        ':timer' => date('Y-m-d H:i:s'),
    ]);
    return intval($pdo->lastInsertId());
}

function crontab_inbox_mark(PDO $pdo, $adminid, array $recordIds, $confirm)
{
    crontab_inbox_ensure_columns($pdo);
    $recordIds = array_values(array_unique(array_filter(array_map('intval', $recordIds))));
    if (empty($recordIds)) {
        return 0;
    }
    $in = implode(',', $recordIds);
    $now = date('Y-m-d H:i:s');
    if ($confirm) {
        $sql = "UPDATE taskmessagesendrecord SET used = '1', usedtime = :t1, confirmend = '1', confirmendtime = :t2
            WHERE adminid = :adminid AND recordid IN ($in) AND (isdel = '0' OR isdel IS NULL OR isdel = 0)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':t1' => $now, ':t2' => $now, ':adminid' => (string)$adminid]);
    } else {
        $sql = "UPDATE taskmessagesendrecord SET used = '1', usedtime = :t1
            WHERE adminid = :adminid AND recordid IN ($in) AND (isdel = '0' OR isdel IS NULL OR isdel = 0)";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':t1' => $now, ':adminid' => (string)$adminid]);
    }
    return $stmt->rowCount();
}
