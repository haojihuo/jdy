<?php
/**
 * jdy2 新增文件（审计修复 B 包）：消息中心 crontab 的鉴权与输入检查。
 *
 * 来源：仓库 server/crontab-patches/files/configs/jdy2_guard.php，由 14-crontab.sh 调 apply-patches.php 复制到
 * <crontab>/configs/（nginx 对 /configs 一律 404，不能被直接访问）。上游代码里对这些函数的调用也是 apply-patches.php 打上的。
 * 部署相关的值（平台企业 id、数据工厂回调前缀等）在同目录的 jdy2_guard_config.php，由 14-crontab.sh 生成；
 * 那个文件不存在时用下面 jdy2_guard_config() 里的默认值（默认值都取「更严」的一边）。
 *
 * 这里全是不依赖框架的普通函数：HTTP 入口（Api.php）和命令行入口（sendmessage.php 等）都能用。
 */

if (!function_exists('jdy2_guard_config')) {

/** @return array 配置（带默认值） */
function jdy2_guard_config()
{
    static $cfg = null;
    if ($cfg !== null) {
        return $cfg;
    }
    $cfg = [
        // enforce：不合规就拒绝；log：只记日志不拒绝（出问题时临时回退用）
        'mode' => 'enforce',
        // 平台企业的 id：只有这家企业的成员能操作平台端消息任务、能带别的企业的 cid
        'platform_company_id' => 1,
        // 数据工厂定时任务允许回调的地址前缀（必须整段前缀匹配），为空 = 一律不允许
        'factory_url_prefixes' => [],
        // 上传：允许的扩展名（小写）与单文件上限（字节）
        'upload_exts' => ['jpg', 'jpeg', 'png', 'gif', 'bmp', 'webp'],
        'upload_max_bytes' => 20 * 1024 * 1024,
        // 建表 / 补列检查的间隔（秒）：这段时间内同一个库不重复执行 CREATE TABLE IF NOT EXISTS
        'schema_check_seconds' => 600,
        // 协议网关（Protocolapi / Protocolstorage）是否开放。默认关，见 jdy2_protocol_gate()
        'protocol_api_enabled' => false,
        // XL（RG-3）：问登录人能管什么的网关地址；平台服务替人调用时带的口令。任一为空 = 该项不可用（查不到范围就拒绝、口令不认）
        'gateway_url' => '',
        'internal_token' => '',
        // 运行时目录（放标记文件、锁文件）；为空时用 <crontab>/runtime
        'runtime_dir' => '',
    ];
    $file = __DIR__ . DIRECTORY_SEPARATOR . 'jdy2_guard_config.php';
    if (is_file($file)) {
        $loaded = include $file;
        if (is_array($loaded)) {
            $cfg = array_merge($cfg, $loaded);
        }
    }
    if (!is_string($cfg['runtime_dir']) || $cfg['runtime_dir'] === '') {
        $cfg['runtime_dir'] = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'runtime';
    }
    return $cfg;
}

function jdy2_guard_log($event, array $context = [])
{
    // 走 php 的 error_log（fpm 池里配了 error_log 文件）；不记 token、不记请求体
    @error_log('[jdy2-guard] ' . $event . ' ' . json_encode($context, JSON_UNESCAPED_UNICODE));
}

/**
 * 当前请求的动作名（小写，不带 act 前缀）。
 * 框架的路由就是路径最后一段「控制器.动作」，这里按同样的规则取；取不出来返回空串，由调用方拒绝，
 * 这样不会出现「框架认得、守卫不认得」的路由写法绕过按动作的限制。
 */
function jdy2_guard_action()
{
    $uri = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI'] : '';
    $path = parse_url($uri, PHP_URL_PATH);
    $last = basename(is_string($path) ? rtrim($path, '/') : '');
    if (preg_match('/^api\.([a-z0-9_]+)$/i', $last, $m)) {
        return strtolower($m[1]);
    }
    return '';
}

/** 只有平台企业成员能调的动作（平台库里的任务管理、全平台的发送明细、cron 清单） */
function jdy2_guard_platform_only_actions()
{
    return [
        'addmessage', 'delmessage', 'updatestatus', 'rebuildpackageexpiry', 'addmessagechangerecord',
        'messagesendrecordlist', 'messagesendrecorddetail', 'messagedeliverybatches', 'messagechangerecordlist',
        'getcrontablist',
    ];
}

/**
 * Api 构造函数里、拿到 /auth/me 结果之后调用（Z-007）。
 *
 * 上游只检查「请求带了 Authorization」：/auth/me 失败只是把 admin_id 置 0，请求照常往下走；
 * cid 直接取请求参数去切企业库，不和 token 所属企业比。所以随便编一个 Bearer、带上任意 cid，
 * 就能读写任何一家企业（以及平台）的消息任务、触发群发。
 *
 * 规则：
 *  1. 必须是 /auth/me 认可的登录用户；
 *  2. 请求带了 cid 时，必须等于该用户 token 所属的企业；平台企业的成员例外（平台端要跨企业推送、看记录）；
 *  3. 平台端的写操作和全平台明细只有平台企业的成员能调；不带 cid 的即时推送（推平台库里的任务）同样；
 *  4. cron 清单页原来免登录公开，现在归入第 3 条（它是浏览器直接打开的页面，带不了登录头，等于关闭；要看请在服务器上看 cron 文件）。
 *
 * @param array $res  请求参数（query + JSON body）
 * @param mixed $user getlocaluser() 的返回值
 * @return array|null null = 放行；否则 ['status' => int, 'error' => string, 'extra' => array]
 */
function jdy2_guard_check($res, $user)
{
    $cfg = jdy2_guard_config();
    $denied = jdy2_guard_decide(is_array($res) ? $res : [], is_array($user) ? $user : [], $cfg);
    if ($denied === null) {
        return null;
    }
    jdy2_guard_log('denied', [
        'action' => jdy2_guard_action(),
        'error' => $denied['error'],
        'cid' => isset($res['cid']) && is_scalar($res['cid']) ? substr((string)$res['cid'], 0, 20) : '',
        'user_id' => isset($user['admin_id']) ? $user['admin_id'] : '',
        'user_company_id' => isset($user['company_id']) ? $user['company_id'] : '',
        'remote' => isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '',
        'mode' => $cfg['mode'],
    ]);
    return $cfg['mode'] === 'log' ? null : $denied;
}

function jdy2_guard_decide(array $res, array $user, array $cfg)
{
    $action = jdy2_guard_action();
    if ($action === '') {
        return ['status' => 400, 'error' => 'route_invalid', 'extra' => []];
    }

    $userId = isset($user['admin_id']) ? (string)$user['admin_id'] : '';
    if ($userId === '' || $userId === '0') {
        return ['status' => 401, 'error' => 'login_required', 'extra' => ['detail' => '登录已失效或令牌无效，请重新登录']];
    }

    $userCid = isset($user['company_id']) ? intval($user['company_id']) : 0;
    $platformCid = intval($cfg['platform_company_id']);
    $isPlatform = $platformCid > 0 && $userCid === $platformCid;

    // 与上游构造函数同一口径：只有「数字且大于 0」的 cid 才会被拿去切企业库
    $cid = (isset($res['cid']) && is_numeric($res['cid'])) ? intval($res['cid']) : 0;
    if ($cid > 0 && $cid !== $userCid && !$isPlatform) {
        return ['status' => 403, 'error' => 'cid_forbidden', 'extra' => ['detail' => '只能操作当前登录企业的数据']];
    }

    // 定时字段在入口统一查（R2-02）：不管是哪个动作带进来的，不合法的值一律不让入库
    if (!jdy2_cron_fields_ok($res)) {
        return ['status' => 400, 'error' => 'invalid_cron_field', 'extra' => ['detail' => '定时时间不合法：分 0-59、时 0-23、日 1-31、月 1-12、星期 0-7，步长至少为 1']];
    }

    if (!$isPlatform) {
        if (in_array($action, jdy2_guard_platform_only_actions(), true)) {
            return ['status' => 403, 'error' => 'platform_only', 'extra' => ['detail' => '该操作仅平台管理端可用']];
        }
        // 即时推送不带 cid 时推的是平台库里的任务
        if ($action === 'pushmessage' && $cid <= 0) {
            return ['status' => 403, 'error' => 'platform_only', 'extra' => ['detail' => '该操作仅平台管理端可用']];
        }
    }
    return null;
}

/**
 * 是否可以把本次请求的 Bearer 存成这家企业的「定时任务调云凭证」（Z-058）。
 * 上游对任何带 cid 的请求都存，伪造的 token 也会覆盖掉真的，企业的定时提醒随即全部鉴权失败。
 * 现在只有「通过了上面的检查、并且 token 确实属于这家企业」才存；平台成员跨企业操作时不存（那不是这家企业的身份）。
 */
function jdy2_guard_may_persist_token($user, $cid)
{
    if (!is_array($user)) {
        return false;
    }
    $userId = isset($user['admin_id']) ? (string)$user['admin_id'] : '';
    $userCid = isset($user['company_id']) ? intval($user['company_id']) : 0;
    return $userId !== '' && $userId !== '0' && intval($cid) > 0 && $userCid === intval($cid);
}

/**
 * 单个 cron 字段是否合法：按取值范围和步长查，不只是查字符集（第二轮 R2-02）。
 * 第一轮只限制了字符集，`99`、`*\/0` 这类值能过检查，但系统的 crontab 命令安装时会因为这一行拒绝整个文件，
 * 全平台的任务清单就停在上一版。接受的写法：逗号分隔的若干项，每项是 `*`、`数字`、`数字-数字`，后面可带 `/步长`；
 * 数字必须在 [$min, $max] 内，区间不能倒着写，步长在 1 到 $max 之间。
 */
function jdy2_cron_field_valid($value, $min, $max)
{
    if (!is_scalar($value)) {
        return false;
    }
    $value = (string)$value;
    if ($value === '' || strlen($value) > 20) {
        return false;
    }
    foreach (explode(',', $value) as $item) {
        if (!preg_match('/^(\*|(\d{1,2})(?:-(\d{1,2}))?)(?:\/(\d{1,2}))?$/', $item, $m)) {
            return false;
        }
        if ($m[1] !== '*') {
            $from = intval($m[2]);
            $to = (isset($m[3]) && $m[3] !== '') ? intval($m[3]) : $from;
            if ($from < $min || $to > $max || $from > $to) {
                return false;
            }
        }
        if (isset($m[4]) && $m[4] !== '') {
            $step = intval($m[4]);
            if ($step < 1 || $step > $max) {
                return false;
            }
        }
    }
    return true;
}

/**
 * 请求里的定时字段是否都合法（Z-057 / R2-02）。
 * 上游把这些字段原样存库、原样拼进 cron 行。两套键名都查：数据工厂任务用 minute / hour / day / month / week，
 * 消息任务（addmessage / addcompanymessage）用 sendminute / sendhour / sendday / sendmonth / sendweek。
 * 没传或传空串的不查（上游会补默认值）。由 jdy2_guard_check 对 Api 的所有动作统一调用。
 */
function jdy2_cron_fields_ok($res)
{
    if (!is_array($res)) {
        return false;
    }
    $ranges = [
        'minute' => [0, 59], 'hour' => [0, 23], 'day' => [1, 31], 'month' => [1, 12], 'week' => [0, 7],
    ];
    foreach ($ranges as $name => $range) {
        foreach ([$name, 'send' . $name] as $key) {
            if (!isset($res[$key]) || $res[$key] === '' || $res[$key] === null) {
                continue;
            }
            if (!jdy2_cron_field_valid($res[$key], $range[0], $range[1])) {
                return false;
            }
        }
    }
    return true;
}

/**
 * 数据工厂定时任务到点要 GET 的地址（Z-057）：只允许配置里列出的前缀（默认只有本机网关的数据工厂回调路径）。
 * 上游允许任意 http(s) 地址：等于让服务器定时去请求内网任何服务，再把响应存进可读回的操作记录里（SSRF）。
 * 入库时（Api.addfactorymessage）和执行时（runfactory.php，针对库里已有的旧任务）各查一次。
 */
function jdy2_factory_url_ok($url)
{
    $url = (string)$url;
    // 先挡掉会让「前缀匹配」失真的写法：空白 / 控制字符、反斜杠、账号口令段（@）、路径回退（..）、片段（#）
    if ($url === '' || strlen($url) > 255 || preg_match('/[\x00-\x20\x7f\\\\@#]/', $url) || strpos($url, '..') !== false) {
        return false;
    }
    $cfg = jdy2_guard_config();
    $prefixes = is_array($cfg['factory_url_prefixes']) ? $cfg['factory_url_prefixes'] : [];
    foreach ($prefixes as $prefix) {
        $prefix = (string)$prefix;
        // 前缀必须以 / 结尾（带路径），否则 http://127.0.0.1:8081 会匹配上 http://127.0.0.1:80811
        if ($prefix !== '' && substr($prefix, -1) === '/' && strpos($url, $prefix) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * 上传检查（Z-101）。上游不限类型、上限接近 100MB、用原文件名落盘。
 * 前端只用它传消息配图，所以只收图片：扩展名在白名单里、大小不超限、内容确实是图片。
 *
 * @param array $file $_FILES['file']
 * @return string|null null = 可以接收；否则是错误码
 */
function jdy2_upload_reject($file)
{
    if (!is_array($file) || !isset($file['size']) || intval($file['size']) <= 0) {
        return null; // 没传文件：交给上游原来的分支（回 '1'）
    }
    $cfg = jdy2_guard_config();
    if (intval($file['size']) > intval($cfg['upload_max_bytes'])) {
        return 'file_too_large';
    }
    $name = isset($file['name']) ? (string)$file['name'] : '';
    if ($name === '' || strlen($name) > 200 || preg_match('/[\x00-\x1f\x7f\/\\\\]/', $name)) {
        return 'file_name_invalid';
    }
    $ext = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === '' || !in_array($ext, (array)$cfg['upload_exts'], true)) {
        return 'file_type_not_allowed';
    }
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    if ($tmp === '' || !is_uploaded_file($tmp) || @getimagesize($tmp) === false) {
        return 'file_not_image';
    }
    return null;
}

/**
 * 协议网关两个控制器（Protocolapi / Protocolstorage）的总闸（第二轮 R2-01）。在它们的构造函数最前面调用。
 *
 * Protocolapi.invoke 能按请求体向任意 host:port 发原始 TCP / UDP / HTTP / MQTT / Modbus 等报文，上游配置允许内网地址，
 * 口令是提交在上游仓库里的默认值：等于公网任何人都能让这台服务器去连本机上「只监听 127.0.0.1」的任何服务。
 * Protocolstorage 只凭请求里的 cid + admin_id 两个数字就读写任意企业的协议配置，不验 token。
 * 平台的前端和各服务都没有用到这两组接口，所以直接关闭：一律回 404。
 * 以后确实要用：在 jdy2_guard_config.php 里把 protocol_api_enabled 设成 true，并且先换掉 configs/protocol_api.php 里的口令、
 * 保持 allow_private_range=false，给 Protocolstorage 补上登录和企业归属检查 —— 这些都做完之前不要打开。
 */
function jdy2_protocol_gate()
{
    $cfg = jdy2_guard_config();
    if (!empty($cfg['protocol_api_enabled']) && $cfg['protocol_api_enabled'] === true) {
        return;
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(404);
    }
    echo json_encode(['ok' => false, 'error' => 'not_found']);
    exit;
}

function jdy2_guard_runtime_dir($sub)
{
    $cfg = jdy2_guard_config();
    $dir = rtrim($cfg['runtime_dir'], '/\\') . DIRECTORY_SEPARATOR . $sub;
    if (!is_dir($dir)) {
        @mkdir($dir, 0770, true);
    }
    return is_dir($dir) && is_writable($dir) ? $dir : '';
}

/**
 * 「这个库的这组建表 / 补列刚检查过，不用再做」（Z-190）。
 * 上游每个请求都执行 CREATE TABLE IF NOT EXISTS（收件箱角标是轮询接口），每次白跑几毫秒还要拿元数据锁。
 * php-fpm 下静态变量活不过一个请求，所以用 runtime 下的标记文件：标记比间隔新就跳过，否则刷新标记并照常执行。
 * 标记写不了（目录没权限）时返回 false，退回上游行为；库被重建后最多过一个间隔就会重新建表。
 *
 * @param string $scope 区分是哪个库（平台库写 platform，企业库写库名或 cid）
 * @param string $name  区分是哪一组表
 * @return bool true = 可以跳过
 */
function jdy2_schema_fresh($scope, $name)
{
    $cfg = jdy2_guard_config();
    $ttl = intval($cfg['schema_check_seconds']);
    if ($ttl <= 0) {
        return false;
    }
    $dir = jdy2_guard_runtime_dir('jdy2-schema');
    if ($dir === '') {
        return false;
    }
    // 文件名里带运行用户：fpm 用户和 cron 用户各用各的标记，互相不用改对方的文件
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : 0;
    $key = preg_replace('/[^A-Za-z0-9_]/', '_', (string)$scope . '__' . (string)$name);
    $file = $dir . DIRECTORY_SEPARATOR . substr($key, 0, 120) . '.' . $uid;
    clearstatcache(true, $file);
    $mtime = @filemtime($file);
    if ($mtime !== false && (time() - $mtime) < $ttl) {
        return true;
    }
    @touch($file);
    return false;
}

/** 同上，库名从连接上现查（一条 SELECT DATABASE()，比 DDL 便宜得多） */
function jdy2_schema_fresh_pdo($pdo, $name)
{
    try {
        $db = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
    } catch (\Exception $e) {
        return false;
    }
    return $db !== '' && jdy2_schema_fresh($db, $name);
}

/**
 * 定时发送的「同一任务同一分钟只跑一次、上一轮没跑完不重入」（Z-124）。
 * 上游只有套餐提醒那条路有锁和去重；普通定时消息取到任务就逐人发：
 * cron 清单里同一行出现两次、上一轮还没发完下一轮又起，都会给同一批人重复发站内信 / 微信消息。
 *
 * 做法（都在 runtime/jdy2-sendonce 下）：
 *  - 运行锁：对「脚本 + 企业 + 任务 + 作业」加非阻塞文件锁，拿不到说明上一轮还在跑；锁随进程结束自动释放。
 *  - 分钟标记：用「排他创建」写一个带当前分钟的标记文件，已存在说明这一分钟已经跑过。
 * 目录不可写时返回 true（照常发，不能因为加固让消息发不出去），并在标准错误里留一句。
 *
 * @return bool true = 可以执行；false = 本次应跳过
 */
function jdy2_send_once($script, $cid, $taskid, $jobid = 0)
{
    static $held = [];
    $dir = jdy2_guard_runtime_dir('jdy2-sendonce');
    if ($dir === '') {
        @fwrite(STDERR, "jdy2: runtime/jdy2-sendonce 不可写，本次没有做重复执行检查\n");
        return true;
    }
    $key = preg_replace('/[^A-Za-z0-9_]/', '_', $script . '_' . intval($cid) . '_' . intval($taskid) . '_' . intval($jobid));

    $lock = @fopen($dir . DIRECTORY_SEPARATOR . $key . '.lock', 'c');
    if ($lock === false) {
        return true;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return false;
    }
    $held[] = $lock; // 留住句柄，锁一直持有到进程结束

    $marker = $dir . DIRECTORY_SEPARATOR . $key . '.' . date('YmdHi');
    $created = @fopen($marker, 'x');
    if ($created === false) {
        return !file_exists($marker); // 已存在 = 这一分钟跑过了；其它原因创建失败则照常执行
    }
    fclose($created);

    // 顺手清掉两天前的分钟标记，目录不会无限增长
    if (mt_rand(1, 50) === 1) {
        $expire = time() - 2 * 86400;
        foreach ((array)@glob($dir . DIRECTORY_SEPARATOR . '*.[0-9]*') as $old) {
            if (is_file($old) && @filemtime($old) < $expire) {
                @unlink($old);
            }
        }
    }
    return true;
}

} // function_exists
