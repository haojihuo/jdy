<?php
/**
 * jdy2-market: MG（应用市场，2026-12；契约 product/15 §6.2 crontab E2、M3 §3.5、§5.2）：消息推送任务的市场内部口，全部逻辑。
 * 入口 web/jdy2_market.php（独立脚本，不走 H2O 的 Api 控制器：Api 构造函数要浏览器的 Bearer、按请求里的 cid 连库、
 * 还会用本次 Bearer 覆盖企业的云端 token 文件，都不适合服务间调用）。由 server/crontab-patches/market-apply-patches.php 复制进来。
 *
 * 头：X-Market-Internal-Token（= configs/jdy2_market_config.php 的 token，来自 jdy2.conf 的 JDY2_CRONTAB_MARKET_TOKEN）
 *     X-Company-Id（企业，> 0；**企业只从这个头取**，请求体 / 查询串里的 cid、company_id 一概不看）、X-User-Id（可选，操作人）、X-Service-Name
 * 带反代头（X-Forwarded-For / X-Real-Ip / X-Forwarded-Host / X-Forwarded-Prefix）一律 404：经 5174 /crontab/ 公网反代进来的当不存在。
 * 返回 {code, message, data}：OK / FORBIDDEN(403) / MARKET_TOKEN_NOT_CONFIGURED(403) / VALIDATION_FAILED(422) / NOT_FOUND(404) /
 *     STATE_CONFLICT(409) / UPSTREAM_UNAVAILABLE(503)；billing 拒绝（402/403/409）原样透传 billing 的回包。
 *
 *   GET  ?ping=1                                  自检（只验口令，不要企业头，不连库）
 *   GET  ?action=export&ids=1,2 | &system_id=4    导出（只导 isdel=0 的；成员 / 部门 → 占位，见 jdy2_market_codec.php）
 *   POST ?action=import   {items:[{key, fields, sendtype?}], bindings, idempotency_key} → {map:{key: 新任务号}}，新任务一律停用
 *   POST ?action=enable   {ids}                    导入以后的启用（照 Api.updatecompanystatus 启用：写 timingtask、刷 cron）
 *   POST ?action=suspend  {ids}                    → {suspended:[{id, prev_state}]}
 *   POST ?action=resume   {items:[{id, prev_state}]}（或 {ids}，按停用时记下的）
 *   POST ?action=delete   {ids}                    软删（isdel=1）+ 停掉它的全部 timingtask + 刷 cron（卸载、回滚用）
 *
 * 原始模式（kit MessagePort 对齐：kit 自己做成员→角色、sendtype 编解码，这里只搬原始数据）：
 *   GET  ?action=list&system_id=4[&sendmanids_format=kit]  → {messages:[库里的原始行 + filterRules]}（照 companymessagedetail；
 *        sendtype、sendmanids 是原串；sendmanids_format=kit 时 sendmanids 改写成 kit 认的 "m:1,m:2,d:3,f:key"）
 *   POST ?action=add  {message:{…原始规则…}, idempotency_key?} → 201 {id}：收 kit 映射好的、带目标企业真实号的规则，
 *        不要 bindings；键名认库列名，也认前端请求名（imageUr1、clickAetionWrl、level、receiveTargets、repeatCycle、pushMethods…）；一律停用
 *   POST ?action=set_enabled {id, enabled}         管理员意义上的启用 / 停用（和 suspend / resume 的精确还原分开；停用会清掉市场停用记号）
 *
 * prev_state（installer 原样存进 ins_suspend_log、原样带回来）：
 *   {"status":"停用"}                                  原来就停着：还原时不动
 *   {"status":"启用","timingtask_ids":[..],"after_t_id":N}  原来启用：只把当时启用着的那几行 timingtask 打开；
 *       表单日期提醒在停用期间新排的作业（t_id > N、作业还没发、时间没过）也一起打开——停用期间 forms 回调照样排作业，只是排成停用。
 *
 * 存储：企业库 jdy2_company_<cid>.taskmessage / taskmessagejob，平台库 timingtask（和上游同一套表、同一套写法）；
 * cron 文件用上游 Timingtask::updateCrontabFiles() 重写（H2O 只初始化、不跑路由）。测试用 $GLOBALS['jdy2_market_store'] 注入。
 */

require_once __DIR__ . '/jdy2_market_codec.php';

if (!function_exists('jdy2_market_handle')) {

    /** 能从包里带进来的列（id、状态、已读 / 已确认、openid、发送时间、删除标记不带） */
    function jdy2_market_fields()
    {
        return ['title', 'sendgrade', 'types', 'sendmantype', 'sendman', 'sendmandeptid', 'sendmanids', 'systemid', 'projectid',
            'contenttype', 'content', 'image', 'imageposition', 'repeat', 'repeatend', 'datefield', 'compare', 'comparenum',
            'comparerate', 'conditiontype', 'condition', 'filter_rules', 'confirm', 'sendstyle', 'sendurl',
            'sendmonth', 'sendday', 'sendhour', 'sendminute', 'sendweek'];
    }

    /** @return array{token: string, runtime_dir: string} */
    function jdy2_market_config()
    {
        if (isset($GLOBALS['jdy2_market_config_override']) && is_array($GLOBALS['jdy2_market_config_override'])) {
            return $GLOBALS['jdy2_market_config_override'] + ['token' => '', 'runtime_dir' => ''];
        }
        static $cfg = null;
        if ($cfg === null) {
            $f = __DIR__ . '/jdy2_market_config.php';
            $c = is_file($f) ? include $f : [];
            $cfg = (is_array($c) ? $c : []) + ['token' => '', 'runtime_dir' => dirname(__DIR__) . '/runtime/jdy2-market'];
        }
        return $cfg;
    }

    function jdy2_market_header(array $server, $name)
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($server[$key]) ? (string)$server[$key] : '';
    }

    function jdy2_market_reply($status, $code, $message = '', array $data = [])
    {
        // 空 data 编成 {} 而不是 []（契约里 data 是对象）
        return [(int)$status, ['code' => $code, 'message' => $message, 'data' => $data ?: (object)[]]];
    }

    function jdy2_market_ok(array $data)
    {
        return [200, ['code' => 'OK', 'message' => '', 'data' => $data]];
    }

    function jdy2_market_invalid(array $errors, array $extra = [])
    {
        return jdy2_market_reply(422, 'VALIDATION_FAILED', '请求参数不完整或格式不对：' . implode('、', array_keys($errors)), ['errors' => $errors] + $extra);
    }

    /** 存储适配：默认连真库；测试注入 sqlite 和假的 cron 刷新 */
    function jdy2_market_store()
    {
        $s = isset($GLOBALS['jdy2_market_store']) && is_array($GLOBALS['jdy2_market_store']) ? $GLOBALS['jdy2_market_store'] : [];
        return $s + [
            'company_pdo' => 'jdy2_market_default_company_pdo',
            'platform_pdo' => 'jdy2_market_default_platform_pdo',
            'refresh_cron' => 'jdy2_market_default_refresh_cron',
            'server_ip' => 'jdy2_market_default_server_ip',
            'crontab_root' => function () {
                return dirname(__DIR__);
            },
            'billing' => 'jdy2_market_default_billing',
        ];
    }

    /**
     * @return array{0: int, 1: array} [HTTP 状态, 响应体]
     */
    function jdy2_market_handle(array $server, $raw, array $query = [])
    {
        foreach (['X-Forwarded-Prefix', 'X-Forwarded-For', 'X-Real-Ip', 'X-Forwarded-Host', 'Forwarded'] as $h) {
            if (jdy2_market_header($server, $h) !== '') {
                return jdy2_market_reply(404, 'NOT_FOUND', '资源不存在');
            }
        }
        $cfg = jdy2_market_config();
        $expected = (string)$cfg['token'];
        $given = jdy2_market_header($server, 'X-Market-Internal-Token');
        if ($expected === '') {
            return jdy2_market_reply(403, 'MARKET_TOKEN_NOT_CONFIGURED', '服务端没有配置市场内部口令');
        }
        if ($given === '' || !hash_equals($expected, $given)) {
            return jdy2_market_reply(403, 'FORBIDDEN', '口令不对');
        }
        $method = isset($server['REQUEST_METHOD']) ? strtoupper((string)$server['REQUEST_METHOD']) : 'GET';
        if ($method === 'GET' && !empty($query['ping'])) {
            return jdy2_market_ok(['ping' => true]);
        }
        $rawCid = jdy2_market_header($server, 'X-Company-Id');
        $cid = ctype_digit($rawCid) ? intval($rawCid) : 0;
        if ($cid <= 0) {
            return jdy2_market_invalid(['X-Company-Id' => ['必须是大于 0 的整数']]);
        }
        $rawUid = jdy2_market_header($server, 'X-User-Id');
        $uid = ctype_digit($rawUid) ? intval($rawUid) : 0;
        $action = isset($query['action']) ? (string)$query['action'] : '';
        $routes = ['export' => 'GET', 'import' => 'POST', 'enable' => 'POST', 'suspend' => 'POST', 'resume' => 'POST', 'delete' => 'POST',
            'list' => 'GET', 'add' => 'POST', 'set_enabled' => 'POST'];
        if (!isset($routes[$action])) {
            return jdy2_market_reply(404, 'NOT_FOUND', '没有这个动作');
        }
        if ($routes[$action] !== $method) {
            return jdy2_market_reply(405, 'METHOD_NOT_ALLOWED', '请求方法不对');
        }
        $in = [];
        if ($method === 'POST') {
            $in = json_decode((string)$raw, true);
            if (!is_array($in)) {
                return jdy2_market_invalid(['body' => ['不是 JSON 对象']]);
            }
        }
        $store = jdy2_market_store();
        try {
            $pdo = call_user_func($store['company_pdo'], $cid);
        } catch (Throwable $e) {
            // 企业库不存在：上游不自动建库（Company.php），这里也不建
            return jdy2_market_reply(409, 'STATE_CONFLICT', '企业库不可用', ['state' => 'company_db_unavailable', 'allowed' => []]);
        }
        try {
            switch ($action) {
                case 'export':
                    return jdy2_market_export($pdo, $cid, $query);
                case 'import':
                    return jdy2_market_import($pdo, $store, $cid, $uid, $in);
                case 'enable':
                    return jdy2_market_enable($pdo, $store, $cid, $uid, $in);
                case 'suspend':
                    return jdy2_market_suspend($pdo, $store, $cid, $in);
                case 'resume':
                    return jdy2_market_resume($pdo, $store, $cid, $uid, $in);
                case 'list':
                    return jdy2_market_list($pdo, $query);
                case 'add':
                    return jdy2_market_add($pdo, $store, $cid, $uid, $in);
                case 'set_enabled':
                    return jdy2_market_set_enabled($pdo, $store, $cid, $uid, $in);
                default:
                    return jdy2_market_delete($pdo, $store, $cid, $in);
            }
        } catch (Throwable $e) {
            error_log('jdy2-market crontab ' . $action . ' cid=' . $cid . ': ' . substr($e->getMessage(), 0, 300));
            return jdy2_market_reply(503, 'UPSTREAM_UNAVAILABLE', '消息中心暂时不可用', ['service' => 'crontab']);
        }
    }

    /** @return list<int> */
    function jdy2_market_ids($raw, $max = 200)
    {
        if (is_string($raw)) {
            $raw = explode(',', $raw);
        }
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $v) {
            if (is_int($v) || (is_string($v) && ctype_digit(trim($v)))) {
                $v = intval($v);
                if ($v > 0) {
                    $out[$v] = $v;
                }
            }
        }
        return array_slice(array_values($out), 0, $max);
    }

    /** taskmessage 有没有这一列（企业库老表、各版本列不全；sendtype 现在就没有） */
    function jdy2_market_columns(PDO $pdo)
    {
        $st = $pdo->query('SELECT * FROM taskmessage WHERE 1 = 0');
        $cols = [];
        for ($i = 0; $i < $st->columnCount(); $i++) {
            $m = $st->getColumnMeta($i);
            if (isset($m['name'])) {
                $cols[$m['name']] = true;
            }
        }
        return $cols;
    }

    /** @return array<int, array> 号 => 行（只看没删的） */
    function jdy2_market_rows(PDO $pdo, array $ids)
    {
        if (!$ids) {
            return [];
        }
        $st = $pdo->prepare('SELECT * FROM taskmessage WHERE isdel = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $st->execute(array_merge(['0'], $ids));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[intval($r['id'])] = $r;
        }
        return $out;
    }

    function jdy2_market_specified(array $row)
    {
        $targets = strtolower((string)(isset($row['sendman']) ? $row['sendman'] : ''));
        return (isset($row['sendmantype']) && $row['sendmantype'] === 'specifial')
            || strpos($targets, 'specified_users') !== false || strpos($targets, 'specifial') !== false;
    }

    // ------------------------------------------------------------------ export

    function jdy2_market_export(PDO $pdo, $cid, array $query)
    {
        $ids = jdy2_market_ids(isset($query['ids']) ? $query['ids'] : '');
        $sid = isset($query['system_id']) && ctype_digit((string)$query['system_id']) ? intval($query['system_id']) : 0;
        if (!$ids && $sid <= 0) {
            return jdy2_market_invalid(['ids' => ['ids 或 system_id 至少给一个']]);
        }
        $where = ['isdel = ?'];
        $args = ['0'];
        if ($ids) {
            $where[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $args = array_merge($args, $ids);
        }
        if ($sid > 0) {
            $where[] = 'systemid = ?';
            $args[] = (string)$sid;
        }
        $st = $pdo->prepare('SELECT * FROM taskmessage WHERE ' . implode(' AND ', $where) . ' ORDER BY id LIMIT 500');
        $st->execute($args);
        $book = jdy2_market_book_new();
        $tasks = [];
        $found = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = intval($row['id']);
            $found[] = $id;
            $fields = [];
            foreach (jdy2_market_fields() as $f) {
                if (array_key_exists($f, $row)) {
                    $fields[$f] = $row[$f] === null ? '' : (string)$row[$f];
                }
            }
            $fields['sendmanids'] = jdy2_market_sendmanids_export(isset($row['sendmanids']) ? $row['sendmanids'] : '', jdy2_market_specified($row), $book, $id);
            $fields['sendmandeptid'] = jdy2_market_depts_export(isset($row['sendmandeptid']) ? $row['sendmandeptid'] : '', $book, $id);
            foreach (['filter_rules', 'condition'] as $f) {
                if (array_key_exists($f, $fields)) {
                    $fields[$f] = jdy2_market_filter_export($fields[$f], $book, $id, $f);
                }
            }
            $sendtype = null;
            if (array_key_exists('sendtype', $row) && trim((string)$row['sendtype']) !== '') {
                $d = jdy2_market_sendtype_decode($row['sendtype']);
                $sendtype = ['label' => $d['label'], 'meta' => $d['meta'] === null ? null : jdy2_market_meta_export($d['meta'], $book, $id)];
            }
            $tasks[] = ['id' => $id, 'status' => (string)$row['status'], 'fields' => $fields, 'sendtype' => $sendtype,
                // kit 要改写的系统 / 栏目号的位置（键名是 crontab 自己的，kit 按键名认不出来）
                'refs' => [['path' => 'fields.systemid', 'kind' => 'sys'], ['path' => 'fields.projectid', 'kind' => 'col'],
                    ['path' => 'fields.filter_rules.systemId', 'kind' => 'sys'], ['path' => 'fields.filter_rules.columnId', 'kind' => 'col'],
                    ['path' => 'sendtype.meta.systemId', 'kind' => 'sys'], ['path' => 'sendtype.meta.columnId', 'kind' => 'col']]];
        }
        return jdy2_market_ok(['tasks' => $tasks, 'placeholders' => jdy2_market_book_list($book), 'missing' => array_values(array_diff($ids, $found))]);
    }

    // ------------------------------------------------------------------ import

    /** 一条包内任务 → 要写的列；错误进 $errors，缺绑定进 $missing */
    function jdy2_market_prepare(array $item, array $bindings, array &$errors, array &$missing, $i)
    {
        $f = isset($item['fields']) && is_array($item['fields']) ? $item['fields'] : null;
        if ($f === null) {
            $errors["items.$i.fields"] = ['fields 必须是对象'];
            return null;
        }
        $row = [];
        foreach (jdy2_market_fields() as $k) {
            if (!array_key_exists($k, $f) || in_array($k, ['sendmanids', 'sendmandeptid', 'filter_rules', 'condition'], true)) {
                continue;
            }
            if (!is_scalar($f[$k]) && $f[$k] !== null) {
                $errors["items.$i.fields.$k"] = ['必须是字符串'];
                continue;
            }
            $row[$k] = $f[$k] === null ? '' : (string)$f[$k];
        }
        jdy2_market_validate_row($row, $errors, "items.$i.fields");
        $row['sendmanids'] = jdy2_market_sendmanids_import(isset($f['sendmanids']) ? $f['sendmanids'] : '', $bindings, $missing);
        $row['sendmandeptid'] = jdy2_market_depts_import(isset($f['sendmandeptid']) ? $f['sendmandeptid'] : [], $bindings, $missing);
        foreach (['filter_rules', 'condition'] as $k) {
            if (array_key_exists($k, $f)) {
                $row[$k] = jdy2_market_filter_import($f[$k], $bindings, $missing);
            }
        }
        $sendtype = null;
        if (isset($item['sendtype']) && is_array($item['sendtype'])) {
            $label = isset($item['sendtype']['label']) && is_scalar($item['sendtype']['label']) ? (string)$item['sendtype']['label'] : '';
            $meta = isset($item['sendtype']['meta']) && is_array($item['sendtype']['meta']) ? jdy2_market_meta_import($item['sendtype']['meta'], $bindings, $missing) : null;
            $sendtype = jdy2_market_sendtype_encode($label, $meta);
        }
        // 运行时状态一律从头来：停用、没人读过、没人确认过；openid 到点按成员表重查（不从别的企业带）
        $row['status'] = '停用';
        $row['readend'] = '0';
        $row['confirmendids'] = '0';
        $row['sendmanopenids'] = '';
        $row['sendtime'] = date('Y-m-d H:i:s');
        $row['isdel'] = '0';
        return ['row' => $row, 'sendtype' => $sendtype];
    }

    /** 行的基本校验（import / add 共用）；错误键 = <$prefix>.<列> */
    function jdy2_market_validate_row(array $row, array &$errors, $prefix)
    {
        $title = isset($row['title']) ? trim($row['title']) : '';
        if ($title === '' || (function_exists('mb_strlen') ? mb_strlen($title, 'UTF-8') : strlen($title)) > 255) {
            $errors["$prefix.title"] = ['title 必填，不超过 255 个字'];
        }
        if (!isset($row['types']) || !in_array($row['types'], ['auto', 'form', 'data'], true)) {
            $errors["$prefix.types"] = ['types 只能是 auto / form / data'];
        }
        if (isset($row['sendmantype']) && !in_array($row['sendmantype'], ['', 'all', 'organization', 'specifial', 'form'], true)) {
            $errors["$prefix.sendmantype"] = ['sendmantype 不认识'];
        }
        foreach (['systemid', 'projectid'] as $k) {
            if (isset($row[$k]) && $row[$k] !== '' && !ctype_digit($row[$k])) {
                $errors["$prefix.$k"] = ['必须是数字（kit 先把逻辑键换成新企业的号）'];
            }
        }
        foreach (['sendmonth', 'sendday', 'sendhour', 'sendminute', 'sendweek'] as $k) {
            if (isset($row[$k]) && !preg_match('/^[0-9*,\/-]{0,64}$/', $row[$k])) {
                $errors["$prefix.$k"] = ['定时字段只能是 cron 字符'];
            }
        }
        foreach ($row as $k => $v) {
            if (strlen($v) > 65535 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $v)) {
                $errors["$prefix.$k"] = ['太长或含控制字符'];
            }
        }
        if (isset($row['sendurl']) && $row['sendurl'] !== '' && !preg_match('#^(https?://|/)#i', $row['sendurl'])) {
            $errors["$prefix.sendurl"] = ['跳转链接只能是 http(s) 或站内路径'];
        }
    }

    function jdy2_market_runtime($sub)
    {
        $dir = rtrim((string)jdy2_market_config()['runtime_dir'], '/');
        if ($dir === '') {
            return '';
        }
        $dir .= '/' . $sub;
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            return '';
        }
        return $dir;
    }

    function jdy2_market_import(PDO $pdo, array $store, $cid, $uid, array $in)
    {
        $items = isset($in['items']) ? $in['items'] : null;
        $bindings = isset($in['bindings']) && is_array($in['bindings']) ? $in['bindings'] : [];
        $idem = isset($in['idempotency_key']) ? trim((string)$in['idempotency_key']) : '';
        if (!is_array($items) || !$items || count($items) > 200 || array_keys($items) !== range(0, count($items) - 1)) {
            return jdy2_market_invalid(['items' => ['items 必须是 1～200 条的数组']]);
        }
        if (strlen($idem) > 128) {
            return jdy2_market_invalid(['idempotency_key' => ['不超过 128 个字符']]);
        }
        $errors = [];
        $missing = [];
        $prepared = [];
        foreach ($items as $i => $item) {
            $key = is_array($item) && isset($item['key']) && is_scalar($item['key']) ? trim((string)$item['key']) : '';
            if ($key === '' || strlen($key) > 128 || isset($prepared[$key])) {
                $errors["items.$i.key"] = ['key 必填、不超过 128 个字符、不能重复'];
                continue;
            }
            $p = jdy2_market_prepare($item, $bindings, $errors, $missing, $i);
            if ($p !== null) {
                $prepared[$key] = $p;
            }
        }
        $missing = array_values(array_unique($missing));
        if ($missing) {
            $errors['bindings'] = ['缺少成员 / 部门占位的绑定，或包里有不是占位的号：' . implode('、', $missing)];
        }
        if ($errors) {
            return jdy2_market_invalid($errors, ['missing_bindings' => $missing]);
        }

        return jdy2_market_persist($pdo, $store, $cid, $uid, $prepared, $idem);
    }

    /**
     * 写库（import / add 共用）：同一家企业排队做；幂等结果存 runtime（30 天），同一个键回同一个 map；套餐检查；事务里逐条插。
     * @param array<string, array{row: array, sendtype: string|null}> $prepared 包内键 => 行
     */
    function jdy2_market_persist(PDO $pdo, array $store, $cid, $uid, array $prepared, $idem)
    {
        $lockDir = jdy2_market_runtime('locks');
        $lock = $lockDir !== '' ? @fopen($lockDir . '/import-' . $cid . '.lock', 'c') : false;
        if ($lock) {
            flock($lock, LOCK_EX);
        }
        try {
            $marker = '';
            if ($idem !== '') {
                $dir = jdy2_market_runtime('idem');
                if ($dir !== '') {
                    $marker = $dir . '/' . hash('sha256', $cid . "\n" . $idem) . '.json';
                    if (is_file($marker)) {
                        $prev = json_decode((string)@file_get_contents($marker), true);
                        if (is_array($prev) && isset($prev['map'])) {
                            return jdy2_market_ok(['map' => $prev['map'], 'duplicate' => true]);
                        }
                    }
                    if (mt_rand(1, 100) === 1) {
                        foreach (glob($dir . '/*.json') ?: [] as $old) {
                            if (@filemtime($old) < time() - 30 * 86400) {
                                @unlink($old);
                            }
                        }
                    }
                }
            }
            $cnt = $pdo->query("SELECT COUNT(*) FROM taskmessage WHERE isdel = '0'")->fetchColumn();
            $denied = call_user_func($store['billing'], $cid, intval($cnt), count($prepared), $uid);
            if (is_array($denied) && isset($denied['status'], $denied['body'])) {
                return [(int)$denied['status'], is_array($denied['body']) ? $denied['body'] : ['code' => 'BILLING_DENIED', 'message' => '', 'data' => (object)[]]];
            }
            $cols = jdy2_market_columns($pdo);
            $map = [];
            $pdo->beginTransaction();
            try {
                foreach ($prepared as $key => $p) {
                    $row = $p['row'];
                    if ($p['sendtype'] !== null) {
                        $row['sendtype'] = $p['sendtype'];
                    }
                    $row = array_intersect_key($row, $cols);
                    $names = array_keys($row);
                    $sql = 'INSERT INTO taskmessage (' . implode(',', array_map(function ($c) {
                        return '`' . $c . '`';
                    }, $names)) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')';
                    $pdo->prepare($sql)->execute(array_values($row));
                    $map[(string)$key] = intval($pdo->lastInsertId());
                }
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                throw $e;
            }
            if ($marker !== '') {
                @file_put_contents($marker, json_encode(['map' => $map]), LOCK_EX);
            }
            return [201, ['code' => 'OK', 'message' => '', 'data' => ['map' => $map, 'duplicate' => false, 'sendtype_stored' => isset($cols['sendtype'])]]];
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
    }

    // ------------------------------------------------------------------ 状态

    function jdy2_market_timing(PDO $tp, $cid, $taskId, $extra = '', array $args = [])
    {
        $st = $tp->prepare("SELECT * FROM timingtask WHERE t_cid = ? AND t_taskid = ? AND t_platform = 'crontab'" . $extra . ' ORDER BY t_id');
        $st->execute(array_merge([(string)$cid, (string)$taskId], $args));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    function jdy2_market_set_timing(PDO $tp, array $tids, $status)
    {
        if (!$tids) {
            return;
        }
        $st = $tp->prepare('UPDATE timingtask SET t_status = ? WHERE t_id IN (' . implode(',', array_fill(0, count($tids), '?')) . ')');
        $st->execute(array_merge([$status], array_values($tids)));
    }

    function jdy2_market_set_status(PDO $pdo, $id, $status)
    {
        $pdo->prepare("UPDATE taskmessage SET status = ? WHERE id = ? AND isdel = '0'")->execute([$status, $id]);
    }

    function jdy2_market_marker($cid, $id)
    {
        $dir = jdy2_market_runtime('suspend');
        return $dir === '' ? '' : $dir . '/' . intval($cid) . '-' . intval($id) . '.json';
    }

    /**
     * 打开一条任务的定时（照 Api.updatecompanystatus 启用）：
     *  - 自定义时间 / 新数据提交（auto、data、空）：有主 timingtask 行就按任务的定时更新并启用，没有就新建一行；表单作业行一律停；
     *  - 表单日期提醒（form）：只打开还没发、时间没过的作业行（上游这里会把已经发过的作业也打开，明年同一天会再发一次，这里不学）。
     * @return int 打开了几行
     */
    function jdy2_market_open_timing(PDO $pdo, PDO $tp, array $store, $cid, $uid, array $task)
    {
        $id = intval($task['id']);
        $types = (string)(isset($task['types']) ? $task['types'] : '');
        if ($types === 'form') {
            return jdy2_market_open_pending_form_jobs($pdo, $tp, $cid, $id, 0);
        }
        $tt = ($types === '' || $types === 'auto') ? 'auto' : $types;
        $formRows = jdy2_market_timing($tp, $cid, $id, " AND t_tasktype = 'form'");
        jdy2_market_set_timing($tp, array_column($formRows, 't_id'), '停用');
        $main = jdy2_market_timing($tp, $cid, $id, " AND (t_tasktype IS NULL OR t_tasktype = '' OR t_tasktype = ?)", [$tt]);
        $week = isset($task['sendweek']) && $task['sendweek'] !== '' ? $task['sendweek'] : '*';
        $sched = [
            't_type' => '定时',
            't_month' => isset($task['sendmonth']) && $task['sendmonth'] !== '' ? $task['sendmonth'] : '*',
            't_day' => isset($task['sendday']) && $task['sendday'] !== '' ? $task['sendday'] : '*',
            't_hour' => isset($task['sendhour']) && $task['sendhour'] !== '' ? $task['sendhour'] : '*',
            't_minute' => isset($task['sendminute']) && $task['sendminute'] !== '' ? $task['sendminute'] : '0',
            't_week' => $week,
            't_tasktype' => $tt,
            't_status' => '启用',
        ];
        if ($main) {
            $sets = implode(', ', array_map(function ($k) {
                return $k . ' = ?';
            }, array_keys($sched)));
            $tp->prepare('UPDATE timingtask SET ' . $sets . ' WHERE t_id = ?')->execute(array_merge(array_values($sched), [$main[0]['t_id']]));
            return 1;
        }
        $title = (string)(isset($task['title']) ? $task['title'] : '');
        $row = $sched + [
            't_adminid' => (string)$uid,
            't_cid' => (string)$cid,
            't_title' => $title,
            't_serverip' => (string)call_user_func($store['server_ip']),
            't_platformid' => '10',
            't_platform' => 'crontab',
            't_task' => rtrim((string)call_user_func($store['crontab_root']), '/') . '/sendcompanymessage.php',
            't_taskid' => (string)$id,
            't_tasktitle' => $title,
        ];
        $names = array_keys($row);
        $tp->prepare('INSERT INTO timingtask (' . implode(',', $names) . ') VALUES (' . implode(',', array_fill(0, count($names), '?')) . ')')->execute(array_values($row));
        return 1;
    }

    /** 表单日期提醒：t_id > $after 的、作业还是 pending 且时间没过的作业行打开 */
    function jdy2_market_open_pending_form_jobs(PDO $pdo, PDO $tp, $cid, $id, $after)
    {
        $rows = jdy2_market_timing($tp, $cid, $id, " AND t_tasktype = 'form' AND t_status = '停用' AND t_id > ?", [intval($after)]);
        if (!$rows) {
            return 0;
        }
        $jobIds = array_values(array_filter(array_map('intval', array_column($rows, 't_jobid'))));
        $pending = [];
        if ($jobIds) {
            try {
                $st = $pdo->prepare("SELECT job_id FROM taskmessagejob WHERE status = 'pending' AND fire_at > ? AND job_id IN (" . implode(',', array_fill(0, count($jobIds), '?')) . ')');
                $st->execute(array_merge([date('Y-m-d H:i:s')], $jobIds));
                $pending = array_flip(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)));
            } catch (Throwable $e) {
                $pending = [];   // 作业表还没建：没有作业可开
            }
        }
        $open = [];
        foreach ($rows as $r) {
            if (isset($pending[intval($r['t_jobid'])])) {
                $open[] = $r['t_id'];
            }
        }
        jdy2_market_set_timing($tp, $open, '启用');
        return count($open);
    }

    function jdy2_market_refresh(array $store)
    {
        try {
            return call_user_func($store['refresh_cron']) === true;
        } catch (Throwable $e) {
            error_log('jdy2-market crontab refresh: ' . substr($e->getMessage(), 0, 300));
            return false;
        }
    }

    function jdy2_market_enable(PDO $pdo, array $store, $cid, $uid, array $in)
    {
        $ids = jdy2_market_ids(isset($in['ids']) ? $in['ids'] : []);
        if (!$ids) {
            return jdy2_market_invalid(['ids' => ['ids 必填']]);
        }
        $tp = call_user_func($store['platform_pdo']);
        $rows = jdy2_market_rows($pdo, $ids);
        $enabled = [];
        foreach ($rows as $id => $row) {
            jdy2_market_set_status($pdo, $id, '启用');
            jdy2_market_open_timing($pdo, $tp, $store, $cid, $uid, $row);
            $enabled[] = $id;
        }
        return jdy2_market_ok(['enabled' => $enabled, 'missing' => array_values(array_diff($ids, $enabled)),
            'cron_refreshed' => $rows ? jdy2_market_refresh($store) : true]);
    }

    function jdy2_market_suspend(PDO $pdo, array $store, $cid, array $in)
    {
        $ids = jdy2_market_ids(isset($in['ids']) ? $in['ids'] : []);
        if (!$ids) {
            return jdy2_market_invalid(['ids' => ['ids 必填']]);
        }
        $tp = call_user_func($store['platform_pdo']);
        $rows = jdy2_market_rows($pdo, $ids);
        $out = [];
        foreach ($rows as $id => $row) {
            $marker = jdy2_market_marker($cid, $id);
            if ($row['status'] !== '启用' && $marker !== '' && is_file($marker)) {
                // 重复停用：回第一次记下的原状态（installer 丢了上次的回包也不会把「启用」记成「停用」）
                $prev = json_decode((string)file_get_contents($marker), true);
                if (is_array($prev)) {
                    $out[] = ['id' => $id, 'prev_state' => $prev];
                    continue;
                }
            }
            if ($row['status'] !== '启用') {
                $out[] = ['id' => $id, 'prev_state' => ['status' => (string)$row['status']]];
                continue;
            }
            $all = jdy2_market_timing($tp, $cid, $id);
            $on = [];
            $max = 0;
            foreach ($all as $t) {
                $max = max($max, intval($t['t_id']));
                if ($t['t_status'] === '启用') {
                    $on[] = intval($t['t_id']);
                }
            }
            $prev = ['status' => '启用', 'timingtask_ids' => $on, 'after_t_id' => $max];
            jdy2_market_set_status($pdo, $id, '停用');
            jdy2_market_set_timing($tp, $on, '停用');
            if ($marker !== '') {
                @file_put_contents($marker, json_encode($prev), LOCK_EX);
            }
            $out[] = ['id' => $id, 'prev_state' => $prev];
        }
        return jdy2_market_ok(['suspended' => $out, 'missing' => array_values(array_diff($ids, array_keys($rows))),
            'cron_refreshed' => $rows ? jdy2_market_refresh($store) : true]);
    }

    function jdy2_market_resume(PDO $pdo, array $store, $cid, $uid, array $in)
    {
        $wanted = [];
        if (isset($in['items']) && is_array($in['items'])) {
            foreach ($in['items'] as $it) {
                $id = is_array($it) && isset($it['id']) && (is_int($it['id']) || ctype_digit((string)$it['id'])) ? intval($it['id']) : 0;
                if ($id > 0 && count($wanted) < 200) {
                    $wanted[$id] = array_key_exists('prev_state', $it) ? $it['prev_state'] : null;
                }
            }
        } else {
            foreach (jdy2_market_ids(isset($in['ids']) ? $in['ids'] : []) as $id) {
                $wanted[$id] = null;
            }
        }
        if (!$wanted) {
            return jdy2_market_invalid(['items' => ['items 必填：[{id, prev_state}]']]);
        }
        $tp = call_user_func($store['platform_pdo']);
        $rows = jdy2_market_rows($pdo, array_keys($wanted));
        $resumed = [];
        $skipped = [];
        foreach ($wanted as $id => $prev) {
            $marker = jdy2_market_marker($cid, $id);
            if ($prev === null && $marker !== '' && is_file($marker)) {
                $prev = json_decode((string)file_get_contents($marker), true);
            }
            if (is_string($prev)) {
                $prev = ['status' => $prev];
            }
            $prevStatus = is_array($prev) && isset($prev['status']) ? (string)$prev['status'] : '';
            if (!isset($rows[$id])) {
                $skipped[] = ['id' => $id, 'reason' => 'missing'];
                continue;
            }
            if ($prevStatus !== '启用' && $prevStatus !== 'enabled') {
                $skipped[] = ['id' => $id, 'reason' => 'prev_not_enabled'];   // 原来就停着的不打开
                continue;
            }
            $row = $rows[$id];
            if ($row['status'] !== '启用') {
                jdy2_market_set_status($pdo, $id, '启用');
                $tids = isset($prev['timingtask_ids']) && is_array($prev['timingtask_ids']) ? array_map('intval', $prev['timingtask_ids']) : null;
                if ($tids === null) {
                    // 调用方没带当时的 timingtask 清单（老记录）：按「启用」的规则重新打开
                    jdy2_market_open_timing($pdo, $tp, $store, $cid, $uid, $row);
                } else {
                    // 只打开当时启用着的、而且确实是这家企业这条任务的行
                    $mine = array_map('intval', array_column(jdy2_market_timing($tp, $cid, $id), 't_id'));
                    jdy2_market_set_timing($tp, array_values(array_intersect($tids, $mine)), '启用');
                    if ((string)$row['types'] === 'form') {
                        jdy2_market_open_pending_form_jobs($pdo, $tp, $cid, $id, isset($prev['after_t_id']) ? intval($prev['after_t_id']) : PHP_INT_MAX);
                    }
                }
            }
            if ($marker !== '' && is_file($marker)) {
                @unlink($marker);
            }
            $resumed[] = $id;
        }
        return jdy2_market_ok(['resumed' => $resumed, 'skipped' => $skipped, 'cron_refreshed' => $rows ? jdy2_market_refresh($store) : true]);
    }

    function jdy2_market_delete(PDO $pdo, array $store, $cid, array $in)
    {
        $ids = jdy2_market_ids(isset($in['ids']) ? $in['ids'] : []);
        if (!$ids) {
            return jdy2_market_invalid(['ids' => ['ids 必填']]);
        }
        $tp = call_user_func($store['platform_pdo']);
        $rows = jdy2_market_rows($pdo, $ids);
        foreach (array_keys($rows) as $id) {
            $pdo->prepare("UPDATE taskmessage SET isdel = '1' WHERE id = ?")->execute([$id]);
            jdy2_market_set_timing($tp, array_column(jdy2_market_timing($tp, $cid, $id), 't_id'), '停用');
            $marker = jdy2_market_marker($cid, $id);
            if ($marker !== '' && is_file($marker)) {
                @unlink($marker);
            }
        }
        return jdy2_market_ok(['deleted' => array_keys($rows), 'missing' => array_values(array_diff($ids, array_keys($rows))),
            'cron_refreshed' => $rows ? jdy2_market_refresh($store) : true]);
    }

    // ------------------------------------------------------------------ 原始模式（kit MessagePort）

    /** sendmanids 各种写法（"1,2"、"m:1,2;d:3;f:x"、"m:1,m:2,f:x"）→ kit 的 "m:1,m:2,d:3,f:x"。全员 / 组织 / 按角色时的成员快照丢掉（到点重拉） */
    function jdy2_market_sendmanids_to_kit($raw, $specifiedUsers)
    {
        $s = jdy2_market_sendmanids_parse($raw, $specifiedUsers);
        $out = [];
        foreach ($s['members'] as $id) {
            $out[] = 'm:' . $id;
        }
        foreach ($s['departments'] as $id) {
            $out[] = 'd:' . $id;
        }
        foreach ($s['fields'] as $f) {
            $out[] = 'f:' . $f;
        }
        return implode(',', $out);
    }

    /** 宽松解析：分号分组，组内逗号分隔，前缀（m: d: f:）对后面没写前缀的项一直有效，项自己写了前缀以项为准 */
    function jdy2_market_sendmanids_parse($raw, $specifiedUsers)
    {
        $out = ['members' => [], 'departments' => [], 'fields' => []];
        $map = ['m' => 'members', 'd' => 'departments', 'f' => 'fields'];
        foreach (preg_split('/[;；]/u', trim((string)$raw)) as $group) {
            $cur = null;
            foreach (explode(',', $group) as $tok) {
                $tok = trim($tok);
                if ($tok === '') {
                    continue;
                }
                if (preg_match('/^([mdf]):(.*)$/i', $tok, $m)) {
                    $cur = strtolower($m[1]);
                    $tok = trim($m[2]);
                    if ($tok === '') {
                        continue;
                    }
                }
                if ($cur === null) {
                    if ($specifiedUsers) {
                        $out['members'][] = $tok;   // 没前缀的老格式：只有「指定人员」时才是成员号
                    }
                    continue;
                }
                $out[$map[$cur]][] = $tok;
            }
        }
        foreach ($out as $k => $v) {
            $out[$k] = array_values(array_unique($v));
        }
        return $out;
    }

    function jdy2_market_list(PDO $pdo, array $query)
    {
        $sid = isset($query['system_id']) && ctype_digit((string)$query['system_id']) ? intval($query['system_id']) : 0;
        if ($sid <= 0) {
            return jdy2_market_invalid(['system_id' => ['必填']]);
        }
        $kit = isset($query['sendmanids_format']) && $query['sendmanids_format'] === 'kit';
        $st = $pdo->prepare("SELECT * FROM taskmessage WHERE isdel = '0' AND systemid = ? ORDER BY id LIMIT 500");
        $st->execute([(string)$sid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            foreach ($row as $k => $v) {
                $row[$k] = $v === null ? '' : (string)$v;
            }
            $row['id'] = intval($row['id']);
            // 和 companymessagedetail 一样补一份解码后的 filterRules
            $rules = json_decode(isset($row['filter_rules']) && $row['filter_rules'] !== '' ? $row['filter_rules'] : (isset($row['condition']) ? $row['condition'] : ''), true);
            $row['filterRules'] = is_array($rules) && $rules ? $rules : ['conditions' => []];
            if ($kit) {
                $row['sendmanids'] = jdy2_market_sendmanids_to_kit($row['sendmanids'], jdy2_market_specified($row));
            }
            $out[] = $row;
        }
        return jdy2_market_ok(['messages' => $out]);
    }

    /** 原始规则 → 要写的行（库列名；前端请求名按上游 addcompanymessage 的对应关系换过来） */
    function jdy2_market_prepare_raw(array $m, array &$errors)
    {
        $alias = ['level' => 'sendgrade', 'receiveTargets' => 'sendman', 'imageUr1' => 'image', 'imagePosition' => 'imageposition',
            'repeatCycle' => 'repeat', 'contentType' => 'contenttype', 'clickAetionWrl' => 'sendurl', 'pushMethods' => 'sendstyle',
            'filterRules' => 'filter_rules', 'systemId' => 'systemid', 'system_id' => 'systemid', 'projectId' => 'projectid',
            'project_id' => 'projectid', 'week' => 'sendweek', 'receiveIds' => 'sendmanids'];
        foreach ($alias as $from => $to) {
            if (array_key_exists($from, $m) && !array_key_exists($to, $m)) {
                $m[$to] = $m[$from];
            }
        }
        if (isset($m['confirmMechanism']) && !isset($m['confirm'])) {
            $m['confirm'] = $m['confirmMechanism'] === 'click_confirm' ? '要求确认已读' : $m['confirmMechanism'];
        }
        $row = [];
        foreach (jdy2_market_fields() as $k) {
            if (!array_key_exists($k, $m)) {
                continue;
            }
            $v = $m[$k];
            if (is_array($v)) {
                $v = in_array($k, ['filter_rules', 'condition'], true) ? json_encode($v, JSON_UNESCAPED_UNICODE) : implode(',', array_map('strval', $v));
            }
            if (!is_scalar($v) && $v !== null) {
                $errors["message.$k"] = ['必须是字符串'];
                continue;
            }
            $row[$k] = $v === null ? '' : (string)$v;
        }
        // 「指定人员」照上游 addcompanymessage 存纯成员号；别的范围原串照存
        if (isset($row['sendmanids']) && isset($row['sendmantype']) && $row['sendmantype'] === 'specifial') {
            $row['sendmanids'] = implode(',', jdy2_market_sendmanids_parse($row['sendmanids'], true)['members']);
        }
        jdy2_market_validate_row($row, $errors, 'message');
        $row['status'] = '停用';
        $row['readend'] = '0';
        $row['confirmendids'] = '0';
        $row['sendmanopenids'] = '';
        $row['sendtime'] = date('Y-m-d H:i:s');
        $row['isdel'] = '0';
        $sendtype = isset($m['sendtype']) && is_scalar($m['sendtype']) && (string)$m['sendtype'] !== '' ? (string)$m['sendtype'] : null;
        return ['row' => $row, 'sendtype' => $sendtype];
    }

    function jdy2_market_add(PDO $pdo, array $store, $cid, $uid, array $in)
    {
        $m = isset($in['message']) && is_array($in['message']) ? $in['message'] : null;
        $idem = isset($in['idempotency_key']) ? trim((string)$in['idempotency_key']) : '';
        if ($m === null) {
            return jdy2_market_invalid(['message' => ['message 必须是对象']]);
        }
        if (strlen($idem) > 128) {
            return jdy2_market_invalid(['idempotency_key' => ['不超过 128 个字符']]);
        }
        $errors = [];
        $p = jdy2_market_prepare_raw($m, $errors);
        if ($errors) {
            return jdy2_market_invalid($errors);
        }
        $r = jdy2_market_persist($pdo, $store, $cid, $uid, ['message' => $p], $idem);
        if (isset($r[1]['data']['map']['message'])) {
            $d = $r[1]['data'];
            return [$r[0], ['code' => 'OK', 'message' => '', 'data' => ['id' => $d['map']['message'], 'duplicate' => $d['duplicate']]
                + (isset($d['sendtype_stored']) ? ['sendtype_stored' => $d['sendtype_stored']] : [])]];
        }
        return $r;
    }

    function jdy2_market_set_enabled(PDO $pdo, array $store, $cid, $uid, array $in)
    {
        $id = isset($in['id']) && (is_int($in['id']) || ctype_digit((string)$in['id'])) ? intval($in['id']) : 0;
        if ($id <= 0 || !isset($in['enabled']) || !is_bool($in['enabled'])) {
            return jdy2_market_invalid(['id' => ['id 必填'], 'enabled' => ['必须是 true / false']]);
        }
        $rows = jdy2_market_rows($pdo, [$id]);
        if (!isset($rows[$id])) {
            return jdy2_market_reply(404, 'NOT_FOUND', '消息任务不存在');
        }
        $tp = call_user_func($store['platform_pdo']);
        if ($in['enabled']) {
            jdy2_market_set_status($pdo, $id, '启用');
            jdy2_market_open_timing($pdo, $tp, $store, $cid, $uid, $rows[$id]);
        } else {
            jdy2_market_set_status($pdo, $id, '停用');
            jdy2_market_set_timing($tp, array_column(jdy2_market_timing($tp, $cid, $id), 't_id'), '停用');
        }
        // 明确启用 / 停用以后，到期还原不再按旧记号改它
        $marker = jdy2_market_marker($cid, $id);
        if ($marker !== '' && is_file($marker)) {
            @unlink($marker);
        }
        return jdy2_market_ok(['id' => $id, 'status' => $in['enabled'] ? '启用' : '停用', 'cron_refreshed' => jdy2_market_refresh($store)]);
    }

    // ------------------------------------------------------------------ 默认存储（真库 + 上游模型）

    /** H2O 只初始化（配置、自动加载），不跑路由：为了用上游 Timingtask / Company 模型建表、取执行机、重写 cron 文件 */
    function jdy2_market_h2o()
    {
        static $booted = false;
        if (!$booted) {
            $root = dirname(__DIR__);
            require_once $root . '/vendor/ybluesky/h2o/h2o.php';
            new \H2O\web\Application(include $root . '/configs/web.php');
            $booted = true;
        }
    }

    function jdy2_market_default_company_pdo($cid)
    {
        require_once __DIR__ . '/cli_pdo.php';
        jdy2_market_h2o();
        // 上游模型建表 + 补列（企业库存在才行；不存在时 Company 构造函数抛 company_db_not_found，不建库）
        $company = new \app\unit\models\Company(intval($cid));
        $company->createtaskmessage();
        return crontab_pdo(intval($cid));
    }

    function jdy2_market_default_platform_pdo()
    {
        require_once __DIR__ . '/cli_pdo.php';
        jdy2_market_h2o();
        $t = new \app\unit\models\Timingtask();
        if (method_exists($t, 'createtimingtask')) {
            $t->createtimingtask();
        }
        return crontab_pdo(0);
    }

    function jdy2_market_default_server_ip()
    {
        jdy2_market_h2o();
        return (new \app\unit\models\Timingtask())->getDefaultServerIp();
    }

    function jdy2_market_default_refresh_cron()
    {
        jdy2_market_h2o();
        return (new \app\unit\models\Timingtask())->updateCrontabFiles() === '1';
    }

    /**
     * 套餐检查（装了 billing 补丁才有）：f_message_push 功能开关 + crontab_tasks 任务数（一次要加 $qty 条）。
     * 回 null = 放行；回 ['status', 'body'] = billing 的拒绝，原样透传。
     */
    function jdy2_market_default_billing($cid, $current, $qty, $uid)
    {
        $f = __DIR__ . '/jdy2_billing.php';
        if (!function_exists('jdy2_billing_feature') && is_file($f)) {
            require_once $f;
        }
        if (!function_exists('jdy2_billing_feature') || !function_exists('jdy2_billing_stock')) {
            return null;
        }
        $denied = jdy2_billing_feature($cid, 'f_message_push', $uid);
        return $denied !== null ? $denied : jdy2_billing_stock($cid, 'crontab_tasks', $current, $qty, $uid);
    }
}
