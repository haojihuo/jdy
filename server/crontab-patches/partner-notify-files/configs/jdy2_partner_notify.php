<?php
/**
 * jdy2（合作伙伴 I 包，2026-12；契约 product/13 §6.4、Z16）：内部「单人站内信」接口的全部逻辑。
 * 入口是 web/jdy2_partner_notify.php（独立脚本，不走 H2O 的 Api 控制器：Api 构造函数要求浏览器的 Bearer、
 * 按请求里的 cid 连租户库，都不适合服务间调用）。由 server/crontab-patches/partner-notify-apply-patches.php 复制进来。
 *
 *   POST /web/jdy2_partner_notify.php
 *   头：X-Jdy2-Notify-Token（= jdy2.conf 的 JDY2_PARTNER_NOTIFY_TOKEN）或 X-Internal-Service-Token（= JDY2_INTERNAL_SERVICE_TOKEN），
 *       任一对上即可；两把都生成在 configs/jdy2_partner_notify_config.php
 *   体：{company_id, user_id, title, content, link?, level?, idempotency_key?}
 *   回：200 {ok:true, id:"0_<recordid>", mqtt:bool, duplicate?:true}；400 参数错；403 口令错；404 经公网反代进来；405 方法错；500 写库失败
 *   GET ?ping=1（带口令）→ 200 {ok:true, ping:true}：部署自检用，不写任何东西。
 *
 * 落在哪：平台库（cid=0）的 taskmessagesendrecord，viewcid = company_id —— 收件箱合并平台库和企业库两处，
 * 平台库这条只在该企业上下文里可见（crontab_inbox_visible_to_company）；company_id=0（自然人主体，Z3）则在任何企业下都可见。
 * 不写企业库，所以不用按 company_id 拼租户库名、也不会因为企业库没建好而失败。
 * **不计 billing 的 messages**：这是平台发的系统通知，不是企业自己的消息推送（不调 jdy2_billing_consume）。
 * MQTT 推送失败不算失败（收件箱已经有了，前端兜底轮询会刷出来）。
 */

if (!function_exists('jdy2_partner_notify_config')) {

    /** @return array{token: string, internal_token: string, runtime_dir: string} */
    function jdy2_partner_notify_config()
    {
        if (isset($GLOBALS['jdy2_partner_notify_config_override']) && is_array($GLOBALS['jdy2_partner_notify_config_override'])) {
            return $GLOBALS['jdy2_partner_notify_config_override'] + ['token' => '', 'internal_token' => '', 'runtime_dir' => ''];
        }
        static $cfg = null;
        if ($cfg === null) {
            $f = __DIR__ . '/jdy2_partner_notify_config.php';
            $c = is_file($f) ? include $f : [];
            $cfg = (is_array($c) ? $c : []) + ['token' => '', 'internal_token' => '', 'runtime_dir' => dirname(__DIR__) . '/runtime/jdy2-partner-notify'];
        }
        return $cfg;
    }

    function jdy2_partner_notify_header(array $server, $name)
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($server[$key]) ? (string)$server[$key] : '';
    }

    /**
     * @return array{0: int, 1: array} [HTTP 状态, 响应体]
     */
    function jdy2_partner_notify_handle(array $server, $raw, array $query = [])
    {
        // 5174 / 域名站点的 /crontab/ 反代会带这几个头：经公网进来的一律当不存在（这是本机服务间接口）
        foreach (['X-Forwarded-Prefix', 'X-Forwarded-For', 'X-Real-Ip', 'X-Forwarded-Host'] as $h) {
            if (jdy2_partner_notify_header($server, $h) !== '') {
                return [404, ['ok' => false, 'error' => 'not_found']];
            }
        }
        $cfg = jdy2_partner_notify_config();
        // 专用口令 X-Jdy2-Notify-Token，或平台公共内部口令 X-Internal-Service-Token（partner-service 现在带的是后者）；任一对上即可
        $expected = (string)$cfg['token'];
        $given = jdy2_partner_notify_header($server, 'X-Jdy2-Notify-Token');
        $expectedInt = (string)$cfg['internal_token'];
        $givenInt = jdy2_partner_notify_header($server, 'X-Internal-Service-Token');
        $okA = $expected !== '' && $given !== '' && hash_equals($expected, $given);
        $okB = $expectedInt !== '' && $givenInt !== '' && hash_equals($expectedInt, $givenInt);
        if (!$okA && !$okB) {
            return [403, ['ok' => false, 'error' => ($expected === '' && $expectedInt === '') ? 'not_configured' : 'token_required']];
        }
        $method = isset($server['REQUEST_METHOD']) ? strtoupper((string)$server['REQUEST_METHOD']) : 'GET';
        if ($method === 'GET' && !empty($query['ping'])) {
            return [200, ['ok' => true, 'ping' => true]];
        }
        if ($method !== 'POST') {
            return [405, ['ok' => false, 'error' => 'method_not_allowed']];
        }

        $in = json_decode((string)$raw, true);
        if (!is_array($in)) {
            return [400, ['ok' => false, 'error' => 'invalid_json']];
        }
        $companyId = isset($in['company_id']) && $in['company_id'] !== null ? $in['company_id'] : 0;
        $userId = isset($in['user_id']) ? $in['user_id'] : 0;
        if (!is_numeric($companyId) || intval($companyId) < 0 || intval($companyId) != $companyId) {
            return [400, ['ok' => false, 'error' => 'invalid_company_id']];
        }
        if (!is_numeric($userId) || intval($userId) <= 0 || intval($userId) != $userId) {
            return [400, ['ok' => false, 'error' => 'invalid_user_id']];
        }
        $companyId = intval($companyId);
        $userId = intval($userId);
        $title = jdy2_partner_notify_clean(isset($in['title']) ? $in['title'] : '', 100);
        $content = jdy2_partner_notify_clean(isset($in['content']) ? $in['content'] : '', 2000, true);
        if ($title === '' || $content === '') {
            return [400, ['ok' => false, 'error' => 'title_and_content_required']];
        }
        $link = trim((string)(isset($in['link']) ? $in['link'] : ''));
        // 只认站内相对路径（/partner-center/overview?id=1）：站内信里的链接不能指向站外（钓鱼）
        if ($link !== '' && (strlen($link) > 500 || $link[0] !== '/' || strpos($link, '//') === 0 || preg_match('/[\x00-\x20\x7f\\\\]/', $link))) {
            return [400, ['ok' => false, 'error' => 'invalid_link']];
        }
        $level = isset($in['level']) && in_array($in['level'], ['normal', 'important', 'urgent'], true) ? $in['level'] : 'normal';
        $idem = isset($in['idempotency_key']) ? trim((string)$in['idempotency_key']) : '';
        if (strlen($idem) > 128) {
            return [400, ['ok' => false, 'error' => 'invalid_idempotency_key']];
        }

        // 幂等：partner-service 外发箱会重试，同一个键只落一条（结果存 runtime 目录 7 天）
        $marker = '';
        if ($idem !== '') {
            $dir = (string)$cfg['runtime_dir'];
            if ($dir !== '' && (is_dir($dir) || @mkdir($dir, 0770, true))) {
                $marker = $dir . '/' . sha1($idem) . '.json';
                if (is_file($marker)) {
                    $prev = json_decode((string)@file_get_contents($marker), true);
                    if (is_array($prev)) {
                        return [200, $prev + ['duplicate' => true]];
                    }
                }
                if (mt_rand(1, 200) === 1) {
                    foreach (glob($dir . '/*.json') ?: [] as $f) {
                        if (@filemtime($f) < time() - 7 * 86400) {
                            @unlink($f);
                        }
                    }
                }
            }
        }

        $meta = [
            'taskmessage_id' => 'partner',
            'adminid' => (string)$userId,
            'title' => $title,
            'content' => $content,
            'type' => 'system',
            'source' => '合作伙伴',
            'origin' => 'platform',
            'level' => $level,
            'imageUrl' => '',
            'actionUrl' => $link,
            'needConfirm' => false,
            'cid' => 0,
            'viewCid' => $companyId,
        ];
        try {
            $inserter = isset($GLOBALS['jdy2_partner_notify_inserter']) ? $GLOBALS['jdy2_partner_notify_inserter'] : 'jdy2_partner_notify_insert';
            $recordId = intval(call_user_func($inserter, $meta));
        } catch (Throwable $e) {
            return [500, ['ok' => false, 'error' => 'insert_failed', 'detail' => substr($e->getMessage(), 0, 200)]];
        }
        if ($recordId <= 0) {
            return [500, ['ok' => false, 'error' => 'insert_failed']];
        }
        $publicId = '0_' . $recordId;
        $payload = [
            'id' => $publicId, 'title' => $title, 'content' => $content, 'type' => 'system', 'source' => '合作伙伴',
            'origin' => 'platform', 'level' => $level, 'imageUrl' => '', 'needConfirm' => false,
            'sendTime' => date('Y-m-d H:i:s'), 'actionUrl' => $link, 'cid' => 0, 'viewCid' => $companyId,
            'taskMessageId' => 'partner', 'read' => false, 'confirmed' => false,
        ];
        $mqtt = false;
        try {
            $publisher = isset($GLOBALS['jdy2_partner_notify_publisher']) ? $GLOBALS['jdy2_partner_notify_publisher'] : 'jdy2_partner_notify_publish';
            $mqtt = (bool)call_user_func($publisher, (string)$userId, $payload);
        } catch (Throwable $e) {
            $mqtt = false;
        }
        $out = ['ok' => true, 'id' => $publicId, 'mqtt' => $mqtt];
        if ($marker !== '') {
            @file_put_contents($marker, json_encode($out), LOCK_EX);
        }
        return [200, $out];
    }

    function jdy2_partner_notify_clean($v, $max, $multiline = false)
    {
        $v = is_scalar($v) ? (string)$v : '';
        $v = $multiline ? preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $v) : preg_replace('/[\x00-\x1f\x7f]/u', '', $v);
        $v = trim((string)$v);
        return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max * 3);
    }

    /** 默认写库：平台库（cid=0）。crontab_pdo / crontab_inbox_insert 来自上游 configs/cli_pdo.php、cli_inbox.php */
    function jdy2_partner_notify_insert(array $meta)
    {
        $pdo = crontab_pdo(0);
        return crontab_inbox_insert($pdo, $meta);
    }

    /** 默认推送：与上游 crontab_send_inbox_one 同一种方式（exec mqtt/publish.php … skip_db） */
    function jdy2_partner_notify_publish($adminid, array $payload)
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', (string)$adminid)) {
            return false;
        }
        $cmd = crontab_php_bin() . ' ' . escapeshellarg(dirname(__DIR__) . '/mqtt/publish.php') . ' '
            . escapeshellarg('partner') . ' ' . escapeshellarg('0') . ' ' . escapeshellarg((string)$adminid) . ' '
            . escapeshellarg(json_encode($payload, JSON_UNESCAPED_UNICODE)) . ' ' . escapeshellarg('skip_db');
        $output = [];
        $code = 0;
        exec($cmd . ' 2>&1', $output, $code);
        return $code === 0;
    }
}
