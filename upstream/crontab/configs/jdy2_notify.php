<?php
/**
 * jdy2（G7 2026-12-19，缺口第 10 项「全平台基本不发通知」）：平台统一的「发通知」内部接口。
 *
 *   POST /web/jdy2_notify.php        （只在本机 127.0.0.1:9217 上用；经公网反代进来一律 404）
 *   头：X-Internal-Service-Token（= 各服务 .env 的 INTERNAL_SERVICE_TOKEN；口令取自 configs/jdy2_partner_notify_config.php 的 internal_token）
 *   体：{
 *     company_id: int>0,
 *     user_ids?: int[],            发给这些人（只发给这家企业里在职的成员，别的人自动略过）
 *     to_admins?: bool,            再加上这家企业的管理员（企业主 + 超级管理员）
 *     title, content,              标题 ≤100 字、正文 ≤2000 字
 *     link?: "/approval-app/..."   站内相对路径，点开消息直接跳过去
 *     level?: normal|important|urgent,
 *     source?: "审批"              收件箱里显示的来源，默认「系统通知」
 *     idempotency_key?: string     同一件事只发一次：按「键 + 收件人」去重，30 天内重复调用不再发
 *     wechat?: bool                默认 true：这家企业接了公众号（填了 AppID 和模板消息 ID）并且收件人绑定了微信，就再发一条模板消息；
 *                                  没接公众号 / 没绑定的只发站内信，不算失败
 *   }
 *   回：200 {ok:true, sent:[uid...], duplicate:[uid...], skipped:[uid...], wechat:{...}}；400 参数错；403 口令错；404 经公网进来；405 方法错；500 全部写库失败
 *   GET ?ping=1（带口令）→ 200 {ok:true, ping:true}
 *
 * 落库方式和 jdy2_partner_notify.php 一样：平台库（cid=0）taskmessagesendrecord，viewcid = company_id，
 * 收件箱只在这家企业里看得到；origin 记成 company，前端归到「企业消息」。MQTT 推送失败不算失败（收件箱已经有了，前端轮询会刷出来）。不计 billing 的 messages。
 */

if (!function_exists('jdy2_notify_handle')) {

    function jdy2_notify_config()
    {
        if (isset($GLOBALS['jdy2_notify_config_override']) && is_array($GLOBALS['jdy2_notify_config_override'])) {
            return $GLOBALS['jdy2_notify_config_override'] + ['internal_token' => '', 'runtime_dir' => '', 'public_base' => '', 'company_service' => ''];
        }
        static $cfg = null;
        if ($cfg === null) {
            $f = __DIR__ . '/jdy2_partner_notify_config.php';
            $c = is_file($f) ? include $f : [];
            $c = is_array($c) ? $c : [];
            $cfg = [
                'internal_token' => isset($c['internal_token']) ? (string)$c['internal_token'] : '',
                'runtime_dir' => dirname(__DIR__) . '/runtime/jdy2-notify',
                'public_base' => 'https://cloud.ddjfb-jdy.com',
                'company_service' => 'http://127.0.0.1:9207',
            ];
        }
        return $cfg;
    }

    function jdy2_notify_header(array $server, $name)
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        return isset($server[$key]) ? (string)$server[$key] : '';
    }

    function jdy2_notify_clean($v, $max, $multiline = false)
    {
        $v = is_scalar($v) ? (string)$v : '';
        $v = $multiline ? preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/u', '', $v) : preg_replace('/[\x00-\x1f\x7f]/u', '', $v);
        $v = trim((string)$v);
        return function_exists('mb_substr') ? mb_substr($v, 0, $max, 'UTF-8') : substr($v, 0, $max * 3);
    }

    /** @return array{0:int,1:array} */
    function jdy2_notify_handle(array $server, $raw, array $query = [])
    {
        foreach (['X-Forwarded-Prefix', 'X-Forwarded-For', 'X-Real-Ip', 'X-Forwarded-Host'] as $h) {
            if (jdy2_notify_header($server, $h) !== '') {
                return [404, ['ok' => false, 'error' => 'not_found']];
            }
        }
        $cfg = jdy2_notify_config();
        $expected = (string)$cfg['internal_token'];
        $given = jdy2_notify_header($server, 'X-Internal-Service-Token');
        if ($expected === '' || $given === '' || !hash_equals($expected, $given)) {
            return [403, ['ok' => false, 'error' => $expected === '' ? 'not_configured' : 'token_required']];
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
        $companyId = isset($in['company_id']) ? $in['company_id'] : 0;
        if (!is_numeric($companyId) || intval($companyId) <= 0 || intval($companyId) != $companyId) {
            return [400, ['ok' => false, 'error' => 'invalid_company_id']];
        }
        $companyId = intval($companyId);
        $userIds = [];
        $rawIds = isset($in['user_ids']) && is_array($in['user_ids']) ? $in['user_ids'] : [];
        if (isset($in['user_id'])) {
            $rawIds[] = $in['user_id'];
        }
        foreach ($rawIds as $u) {
            if (is_numeric($u) && intval($u) > 0 && intval($u) == $u) {
                $userIds[] = intval($u);
            }
        }
        $toAdmins = !empty($in['to_admins']);
        if (empty($userIds) && !$toAdmins) {
            return [400, ['ok' => false, 'error' => 'no_recipient']];
        }
        if (count($userIds) > 500) {
            return [400, ['ok' => false, 'error' => 'too_many_recipients']];
        }
        $title = jdy2_notify_clean(isset($in['title']) ? $in['title'] : '', 100);
        $content = jdy2_notify_clean(isset($in['content']) ? $in['content'] : '', 2000, true);
        if ($title === '' || $content === '') {
            return [400, ['ok' => false, 'error' => 'title_and_content_required']];
        }
        $link = trim((string)(isset($in['link']) ? $in['link'] : ''));
        if ($link !== '' && (strlen($link) > 500 || $link[0] !== '/' || strpos($link, '//') === 0 || preg_match('/[\x00-\x20\x7f\\\\]/', $link))) {
            return [400, ['ok' => false, 'error' => 'invalid_link']];
        }
        $level = isset($in['level']) && in_array($in['level'], ['normal', 'important', 'urgent'], true) ? $in['level'] : 'normal';
        $source = jdy2_notify_clean(isset($in['source']) ? $in['source'] : '', 20);
        if ($source === '') {
            $source = '系统通知';
        }
        $idem = isset($in['idempotency_key']) ? trim((string)$in['idempotency_key']) : '';
        if (strlen($idem) > 160) {
            return [400, ['ok' => false, 'error' => 'invalid_idempotency_key']];
        }
        $wechat = !array_key_exists('wechat', $in) || !empty($in['wechat']);

        // 收件人：只认这家企业在职的成员；管理员 = 企业主 + 超级管理员
        try {
            $resolver = isset($GLOBALS['jdy2_notify_resolver']) ? $GLOBALS['jdy2_notify_resolver'] : 'jdy2_notify_resolve_members';
            $resolved = call_user_func($resolver, $companyId, $userIds, $toAdmins);
        } catch (Throwable $e) {
            return [500, ['ok' => false, 'error' => 'resolve_failed', 'detail' => substr($e->getMessage(), 0, 200)]];
        }
        $members = array_values(array_unique(array_map('intval', isset($resolved['members']) ? $resolved['members'] : [])));
        $skipped = array_values(array_diff($userIds, $members));

        $sent = [];
        $dup = [];
        $failed = [];
        $dir = (string)$cfg['runtime_dir'];
        $useMarker = $idem !== '' && $dir !== '' && (is_dir($dir) || @mkdir($dir, 0770, true));
        if ($useMarker && mt_rand(1, 200) === 1) {
            foreach (glob($dir . '/*.m') ?: [] as $f) {
                if (@filemtime($f) < time() - 30 * 86400) {
                    @unlink($f);
                }
            }
        }
        foreach ($members as $uid) {
            $marker = '';
            if ($useMarker) {
                $marker = $dir . '/' . sha1($idem . '|' . $companyId . '|' . $uid) . '.m';
                $fh = @fopen($marker, 'x');
                if ($fh === false) {
                    $dup[] = $uid;
                    continue;
                }
                fclose($fh);
            }
            $meta = [
                'taskmessage_id' => 'jdy2-notify',
                'adminid' => (string)$uid,
                'title' => $title,
                'content' => $content,
                'type' => 'system',
                'source' => $source,
                'origin' => 'company', // 审批、单据、留言、费用都是这家企业自己的事：归到「企业消息」，手机消息页默认就看得到
                'level' => $level,
                'imageUrl' => '',
                'actionUrl' => $link,
                'needConfirm' => false,
                'cid' => 0,
                'viewCid' => $companyId,
            ];
            try {
                $inserter = isset($GLOBALS['jdy2_notify_inserter']) ? $GLOBALS['jdy2_notify_inserter'] : 'jdy2_notify_insert';
                $recordId = intval(call_user_func($inserter, $meta));
            } catch (Throwable $e) {
                $recordId = 0;
            }
            if ($recordId <= 0) {
                if ($marker !== '') {
                    @unlink($marker);
                }
                $failed[] = $uid;
                continue;
            }
            $sent[] = $uid;
            $payload = [
                'id' => '0_' . $recordId, 'title' => $title, 'content' => $content, 'type' => 'system', 'source' => $source,
                'origin' => 'company', 'level' => $level, 'imageUrl' => '', 'needConfirm' => false,
                'sendTime' => date('Y-m-d H:i:s'), 'actionUrl' => $link, 'cid' => 0, 'viewCid' => $companyId,
                'taskMessageId' => 'jdy2-notify', 'read' => false, 'confirmed' => false,
            ];
            try {
                $publisher = isset($GLOBALS['jdy2_notify_publisher']) ? $GLOBALS['jdy2_notify_publisher'] : 'jdy2_notify_publish';
                call_user_func($publisher, (string)$uid, $payload);
            } catch (Throwable $e) {
                // 推送失败不算失败：收件箱里已经有了
            }
        }
        if (!empty($members) && empty($sent) && empty($dup)) {
            return [500, ['ok' => false, 'error' => 'insert_failed', 'failed' => $failed]];
        }

        $wx = ['status' => 'off'];
        if ($wechat && !empty($sent)) {
            try {
                $wxSender = isset($GLOBALS['jdy2_notify_wechat']) ? $GLOBALS['jdy2_notify_wechat'] : 'jdy2_notify_wechat_send';
                $wx = call_user_func($wxSender, $companyId, $sent, $title, $content, $link);
            } catch (Throwable $e) {
                $wx = ['status' => 'failed', 'error' => substr($e->getMessage(), 0, 120)];
            }
        }
        return [200, ['ok' => true, 'sent' => $sent, 'duplicate' => $dup, 'skipped' => $skipped, 'failed' => $failed, 'wechat' => $wx]];
    }

    /** 这家企业在职的成员里，哪些是要发的人（+ 管理员） */
    function jdy2_notify_resolve_members($companyId, array $userIds, $toAdmins)
    {
        $pdo = crontab_pdo(0);
        $out = [];
        if (!empty($userIds)) {
            $in = implode(',', array_fill(0, count($userIds), '?'));
            $st = $pdo->prepare("SELECT user_id FROM jdy2_newcube_users.user_companies WHERE company_id = ? AND member_status = 'active' AND user_id IN ($in)");
            $st->execute(array_merge([$companyId], $userIds));
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) {
                $out[] = intval($u);
            }
        }
        if ($toAdmins) {
            $st = $pdo->prepare("SELECT user_id FROM jdy2_newcube_users.user_companies WHERE company_id = ? AND member_status = 'active' AND (is_owner = 1 OR permission_level = 'super_admin') ORDER BY user_id LIMIT 20");
            $st->execute([$companyId]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) {
                $out[] = intval($u);
            }
        }
        return ['members' => array_values(array_unique($out))];
    }

    function jdy2_notify_insert(array $meta)
    {
        $pdo = crontab_pdo(0);
        return crontab_inbox_insert($pdo, $meta);
    }

    function jdy2_notify_publish($adminid, array $payload)
    {
        if (!preg_match('/^[a-zA-Z0-9_-]+$/', (string)$adminid)) {
            return false;
        }
        $cmd = crontab_php_bin() . ' ' . escapeshellarg(dirname(__DIR__) . '/mqtt/publish.php') . ' '
            . escapeshellarg('jdy2-notify') . ' ' . escapeshellarg('0') . ' ' . escapeshellarg((string)$adminid) . ' '
            . escapeshellarg(json_encode($payload, JSON_UNESCAPED_UNICODE)) . ' ' . escapeshellarg('skip_db');
        $output = [];
        $code = 0;
        exec($cmd . ' 2>&1', $output, $code);
        return $code === 0;
    }

    /**
     * 公众号模板消息：只有这家企业填了公众号 AppID 和模板消息 ID、收件人绑定过微信时才发。
     * 交给 company-service 的推送队列（POST /api/v1/weixin/pushes，push_mode=template），它异步发、自己记结果。
     */
    function jdy2_notify_wechat_send($companyId, array $userIds, $title, $content, $link)
    {
        $pdo = crontab_pdo(0);
        $st = $pdo->prepare('SELECT appid, msg_template_id FROM jdy2_newcube_company.company_weixin_config WHERE company_id = ? LIMIT 1');
        $st->execute([$companyId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || trim((string)$row['appid']) === '' || trim((string)$row['msg_template_id']) === '') {
            return ['status' => 'not_connected'];
        }
        $in = implode(',', array_fill(0, count($userIds), '?'));
        $db = 'jdy2_company_' . intval($companyId);
        $st = $pdo->prepare("SELECT openid FROM `$db`.weixin_member_bind WHERE iam_user_id IN ($in) OR (iam_user_id IS NULL AND user_id IN ($in))");
        $st->execute(array_merge($userIds, $userIds));
        $openids = array_values(array_unique(array_filter(array_map('trim', $st->fetchAll(PDO::FETCH_COLUMN)))));
        if (empty($openids)) {
            return ['status' => 'no_bound_user'];
        }
        $cfg = jdy2_notify_config();
        $body = [
            'push_mode' => 'template',
            'title' => $title,
            'content' => function_exists('mb_substr') ? mb_substr($content, 0, 180, 'UTF-8') : substr($content, 0, 540),
            'target_openids' => $openids,
        ];
        if ($link !== '') {
            $body['link_url'] = rtrim((string)$cfg['public_base'], '/') . $link;
        }
        $ch = curl_init(rtrim((string)$cfg['company_service'], '/') . '/api/v1/weixin/pushes');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'Content-Type: application/json',
                'X-Company-Id: ' . intval($companyId),
                'X-Internal-Service-Token: ' . (string)$cfg['internal_token'],
                'X-Service-Name: crontab-notify',
            ],
        ]);
        $resp = curl_exec($ch);
        $code = intval(curl_getinfo($ch, CURLINFO_HTTP_CODE));
        curl_close($ch);
        if ($resp === false || $code < 200 || $code >= 300) {
            return ['status' => 'failed', 'http' => $code];
        }
        return ['status' => 'queued', 'count' => count($openids)];
    }
}
