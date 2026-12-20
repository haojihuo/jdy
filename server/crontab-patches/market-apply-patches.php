#!/usr/bin/env php
<?php
/**
 * jdy2-market: MG：给消息中心 crontab 装「应用市场内部口」（契约 product/15 §6.2 crontab E2；由 MD 包的 27-market-installer.sh 调用）。
 *
 * 用法：php market-apply-patches.php <crontab 根目录> [--check] [--conf=/opt/jdy2/jdy2.conf]
 *   要在 apply-patches.php（审计：库名 jdy2_company_<cid>）之后执行；和 billing / partner-notify 补丁互不依赖。
 *   可反复执行：每次都覆盖复制新文件、重新生成口令配置，结果相同（幂等）。
 *
 * 做两件事（**不改 crontab 上游任何已有文件**，所以没有锚点）：
 *   1. 复制 market-files/ 下的新文件：
 *        configs/jdy2_market.php        全部逻辑（口令、导出 / 导入 / 启用 / 停用 / 还原 / 删除、刷 cron）
 *        configs/jdy2_market_codec.php  sendtype.__meta、sendmanids、filter_rules 的编解码（纯函数）
 *        web/jdy2_market.php            入口（nginx 的 \.php$ 规则直接执行它，不经过 H2O 路由）
 *   2. 生成 configs/jdy2_market_config.php（口令 + 运行目录）：口令从 jdy2.conf 的 JDY2_CRONTAB_MARKET_TOKEN 读
 *      （环境变量同名优先），不回显；文件 0640，已有文件的属组沿用（首次的属组由部署脚本照 db.php 设）。
 *      口令为空时不生成：接口一律 403 MARKET_TOKEN_NOT_CONFIGURED。
 *   --check 只检查依赖的上游形状（函数名、库名补丁、H2O 入口），不写任何文件。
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
    fwrite(STDERR, "用法: php market-apply-patches.php <crontab 根目录> [--check] [--conf=<jdy2.conf>]\n");
    exit(2);
}
// 写进配置的运行目录要是绝对路径（php-fpm 的工作目录不是这里），相对路径调用也一样
$root = realpath($root);

// 依赖的上游形状：变了就别装（装上去也是 500 或者写错库）
$need = [
    // 库名要是 jdy2 的 jdy2_company_<cid>（审计补丁改的），否则会连到别的库
    'configs/cli_pdo.php' => ['function crontab_pdo(', "'jdy2_company_'"],
    'configs/web.php' => ["'basePath'"],
    'vendor/ybluesky/h2o/h2o.php' => ['abstract class H2O'],
    'apps/unit/models/Timingtask.php' => ['function updateCrontabFiles(', 'function getDefaultServerIp(', 'function createtimingtask('],
    'apps/unit/models/Company.php' => ['function createtaskmessage(', 'company_db_not_found'],
    'sendcompanymessage.php' => ['crontab_pdo('],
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
$src = __DIR__ . '/market-files';
if (!is_dir($src)) {
    $fail[] = "缺 $src";
}
if ($fail) {
    fwrite(STDERR, "crontab 应用市场内部口：上游形状对不上，没有安装：\n  ! " . implode("\n  ! ", $fail) . "\n");
    exit(1);
}
if ($checkOnly) {
    echo "check 通过：可以安装 crontab 应用市场内部口\n";
    exit(0);
}

$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($src) + 1);
    $dst = $root . '/' . $rel;
    if (!is_dir(dirname($dst))) {
        mkdir(dirname($dst), 0755, true);
    }
    if (is_file($dst) && sha1_file($dst) === sha1_file($f->getPathname())) {
        echo "  = 未变    $rel\n";
        continue;
    }
    if (!copy($f->getPathname(), $dst)) {
        fwrite(STDERR, "复制失败：$rel\n");
        exit(1);
    }
    @chmod($dst, 0644);
    echo "  + 新文件  $rel\n";
}

// jdy2.conf 是 shell 键值文件，这里只读一个键，不执行它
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
$token = $readConf('JDY2_CRONTAB_MARKET_TOKEN');
$cfgFile = $root . '/configs/jdy2_market_config.php';
$runtime = $root . '/runtime/jdy2-market';
if ($token === '') {
    echo "  ~ 没有 JDY2_CRONTAB_MARKET_TOKEN：不生成口令配置，市场内部口一律 403\n";
} else {
    $php = "<?php\n// jdy2-market: MG：由 server/crontab-patches/market-apply-patches.php 生成，别手改。含内部口令，权限 640。\nreturn "
        . var_export(['token' => $token, 'runtime_dir' => $runtime], true) . ";\n";
    if (is_file($cfgFile) && (string)file_get_contents($cfgFile) === $php) {
        echo "  = 未变    configs/jdy2_market_config.php\n";
    } else {
        $tmp = $cfgFile . '.tmp';
        $old = umask(0027);
        $ok = file_put_contents($tmp, $php) !== false && chmod($tmp, 0640);
        // 已有文件的属组沿用（php-fpm 的运行组要能读），免得每次重装都要部署脚本再 chgrp 一次
        if ($ok && is_file($cfgFile)) {
            @chgrp($tmp, filegroup($cfgFile));
        }
        $ok = $ok && rename($tmp, $cfgFile);
        umask($old);
        if (!$ok) {
            @unlink($tmp);
            fwrite(STDERR, "写入失败：configs/jdy2_market_config.php\n");
            exit(1);
        }
        echo "  + 已生成  configs/jdy2_market_config.php（口令已写入，未回显）\n";
    }
}
if (!is_dir($runtime)) {
    @mkdir($runtime, 0770, true);
}
echo "crontab 应用市场内部口：已安装\n";
exit(0);
