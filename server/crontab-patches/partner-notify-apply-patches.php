#!/usr/bin/env php
<?php
/**
 * jdy2：给消息中心 crontab 加「内部单人站内信」接口（合作伙伴 I 包，2026-12；契约 product/13 §6.4、Z16）。
 *
 * 用法：php partner-notify-apply-patches.php <crontab 根目录> [--check] [--conf=/opt/jdy2/jdy2.conf]
 *   必须在 apply-patches.php（审计）和 billing-apply-patches.php（计费）之后执行（14-crontab.sh 第 2.8 步）。
 *   可反复执行：每次都覆盖复制新文件、重新生成口令配置，结果相同。
 *
 * 做两件事（**不改 crontab 上游任何已有文件**，所以没有锚点）：
 *   1. 复制 partner-notify-files/ 下的新文件：
 *        configs/jdy2_partner_notify.php   全部逻辑（口令、参数校验、幂等、写平台库收件箱、MQTT 推送）
 *        web/jdy2_partner_notify.php       入口（nginx 的 \.php$ 规则直接执行它，不经过 H2O 路由）
 *   2. 生成 configs/jdy2_partner_notify_config.php（口令 + 运行目录）：口令从 jdy2.conf 的 JDY2_PARTNER_NOTIFY_TOKEN 读
 *      （环境变量同名优先），不回显；文件 0640，属组由 14-crontab.sh 按 db.php 的做法设。口令为空时不生成：接口一律 403。
 *   --check 只检查依赖的上游函数在不在（crontab_pdo、crontab_inbox_insert、crontab_php_bin、mqtt/publish.php），不写文件。
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = isset($argv[1]) ? rtrim($argv[1], '/') : '';
$checkOnly = in_array('--check', $argv, true);
$confPath = '/opt/jdy2/jdy2.conf';
foreach ($argv as $a) {
    if (strpos($a, '--conf=') === 0) {
        $confPath = substr($a, 7);
    }
}
if ($root === '' || !is_dir($root . '/configs') || !is_dir($root . '/web')) {
    fwrite(STDERR, "用法: php partner-notify-apply-patches.php <crontab 根目录> [--check] [--conf=<jdy2.conf>]\n");
    exit(2);
}

// 依赖的上游形状：函数名变了就别装（装上去也是 500）
$need = [
    'configs/cli_pdo.php' => ['function crontab_pdo(', 'function crontab_php_bin('],
    'configs/cli_inbox.php' => ['function crontab_inbox_insert(', 'function crontab_inbox_visible_to_company('],
    'mqtt/publish.php' => ['skip_db'],
];
$fail = [];
foreach ($need as $file => $needles) {
    $text = is_file("$root/$file") ? (string)file_get_contents("$root/$file") : null;
    if ($text === null) {
        $fail[] = "$file 不存在";
        continue;
    }
    foreach ($needles as $n) {
        if (strpos($text, $n) === false) {
            $fail[] = "$file 里找不到 $n";
        }
    }
}
if ($fail) {
    fwrite(STDERR, "crontab 合作伙伴站内信：上游形状对不上，没有安装：\n  ! " . implode("\n  ! ", $fail) . "\n");
    exit(1);
}
if ($checkOnly) {
    echo "check 通过：可以安装合作伙伴站内信接口\n";
    exit(0);
}

$src = __DIR__ . '/partner-notify-files';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($src) + 1);
    $dst = $root . '/' . $rel;
    if (!is_dir(dirname($dst))) {
        mkdir(dirname($dst), 0755, true);
    }
    if (!copy($f->getPathname(), $dst)) {
        fwrite(STDERR, "复制失败：$rel\n");
        exit(1);
    }
    echo "  + 新文件  $rel\n";
}

// jdy2.conf 是 shell 键值文件，这里只读一个键，不执行它
// 两把口令：JDY2_PARTNER_NOTIFY_TOKEN（专用，X-Jdy2-Notify-Token）、JDY2_INTERNAL_SERVICE_TOKEN（平台公共内部口令，X-Internal-Service-Token；
// partner-service 的 NotifyDispatcher 目前带的是这一把）。任一对上即放行。
$readConf = function ($key) use ($confPath) {
    $val = '';
    if (is_file($confPath) && is_readable($confPath)) {
        foreach (file($confPath, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\s*(?:export\s+)?' . $key . '=(.*)$/', $line, $m)) {
                $v = trim($m[1]);
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                    $v = substr($v, 1, -1);
                }
                $val = $v;
            }
        }
    }
    $e = getenv($key);
    return ($e !== false && $e !== '') ? $e : $val;
};
$token = $readConf('JDY2_PARTNER_NOTIFY_TOKEN');
$internalToken = $readConf('JDY2_INTERNAL_SERVICE_TOKEN');
$cfgFile = $root . '/configs/jdy2_partner_notify_config.php';
if ($token === '') {
    echo "  ~ 没有 JDY2_PARTNER_NOTIFY_TOKEN（还没跑 24-partner-service.sh？）：不生成口令配置，接口一律 403\n";
} else {
    $php = "<?php\n// jdy2：由 server/crontab-patches/partner-notify-apply-patches.php 生成，别手改。含内部口令，权限 640。\nreturn "
        . var_export(['token' => $token, 'internal_token' => $internalToken, 'runtime_dir' => $root . '/runtime/jdy2-partner-notify'], true) . ";\n";
    $tmp = $cfgFile . '.tmp';
    $old = umask(0027);
    $ok = file_put_contents($tmp, $php) !== false && chmod($tmp, 0640) && rename($tmp, $cfgFile);
    umask($old);
    if (!$ok) {
        fwrite(STDERR, "写入失败：configs/jdy2_partner_notify_config.php\n");
        exit(1);
    }
    echo "  + 已生成  configs/jdy2_partner_notify_config.php（口令已写入，未回显）\n";
}
if (!is_dir($root . '/runtime/jdy2-partner-notify')) {
    @mkdir($root . '/runtime/jdy2-partner-notify', 0770, true);
}
echo "crontab 合作伙伴站内信接口：已安装\n";
exit(0);
