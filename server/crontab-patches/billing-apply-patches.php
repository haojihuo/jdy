#!/usr/bin/env php
<?php
/**
 * jdy2：给消息中心 crontab 打「套餐钱包」补丁（C 包，2026-12）。契约 product/10 §3：crontab_tasks、messages、f_message_push。
 *
 * 用法：php billing-apply-patches.php <crontab 根目录> [--check] [--conf=/opt/jdy2/jdy2.conf]
 *   必须在 apply-patches.php（审计 B 包）之后执行：本文件的锚点不依赖它，但两者都在 Api.php 顶部 require 之后插行。
 *   --check 只检查锚点、不写任何文件。规则同 apply-patches.php：锚点数量不对就一个文件都不改、非 0 退出；已打过跳过，可反复执行。
 *
 * 做三件事：
 *   1. 复制 billing-files/ 下的新文件（configs/jdy2_billing.php：全部逻辑都在里面）。
 *   2. 生成 configs/jdy2_billing_config.php（billing 地址 + 内部口令）：值从 jdy2.conf 的 JDY2_BILLING_PORT、
 *      JDY2_BILLING_INTERNAL_TOKEN 读（环境变量同名优先），不回显口令；文件 0640，属组由调用的部署脚本按 configs/db.php 的做法设。
 *      口令为空时不生成 / 不覆盖：crontab 侧所有检查放行（与改造前一致）。
 *   3. 锚点补丁（清单如下，「动了 crontab 上游哪里」以此为准）：
 *      apps/unit/controllers/Api.php  +3 处：引入 jdy2_billing.php；actAddcompanymessage 写库前查功能开关和任务数；
 *                                            actPushmessage（企业）发送前按接收人数记 messages
 *      sendcompanymessage.php          +2 处：引入；定时发送前按接收人数记 messages（超额本轮不发）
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
if ($root === '' || !is_dir($root . '/apps/unit/controllers')) {
    fwrite(STDERR, "用法: php billing-apply-patches.php <crontab 根目录> [--check] [--conf=<jdy2.conf>]\n");
    exit(2);
}

$MARK = 'jdy2-billing:';

$patches = [
    [
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK load",
        'anchor' => "require_once dirname(__DIR__, 3) . '/configs/cli_delivery.php';\n",
        'mode' => 'after',
        'text' => "require_once dirname(__DIR__, 3) . '/configs/jdy2_billing.php'; // $MARK load\n",
    ],
    [
        // 新建企业定时消息任务：功能没开回 403 FEATURE_NOT_IN_PLAN，任务数满了回 402 QUOTA_EXCEEDED（billing 的 body 原样）
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK crontab_tasks",
        'anchor' => "\t\t\$newId = \$this->companyinfo->addtables('taskmessage', \$arr);\n",
        'mode' => 'before',
        'text' => "\t\t\$jdy2Billing = jdy2_billing_guard_new_task(\$this->company_id, \$this->companyinfo, intval(\$this->admin_id)); // $MARK crontab_tasks\n"
            . "\t\tif (\$jdy2Billing !== null) {\n"
            . "\t\t\t\$this->jsonOut(\$jdy2Billing['body'], \$jdy2Billing['status']);\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n",
    ],
    [
        // 即时推送（企业，cid > 0；平台 cid = 0 的分支在前面已经 return）：按接收人数先记账，超额不发
        'file' => 'apps/unit/controllers/Api.php',
        'marker' => "$MARK messages (push)",
        'anchor' => "\t\tif (\$wantInbox) {\n",
        'mode' => 'before',
        'text' => "\t\t\$jdy2Billing = jdy2_billing_consume(\$cid, 'messages', count(\$adminids), jdy2_billing_push_key(\$cid, \$taskmessage_id, \$adminids, is_array(\$res) ? \$res : [], \$message), intval(\$this->admin_id), ['ref_type' => 'taskmessage', 'ref_id' => (string)\$taskmessage_id]); // $MARK messages (push)\n"
            . "\t\tif (\$jdy2Billing !== null) {\n"
            . "\t\t\t\$this->jsonOut(\$jdy2Billing['body'], \$jdy2Billing['status']);\n"
            . "\t\t\treturn;\n"
            . "\t\t}\n",
    ],
    [
        'file' => 'sendcompanymessage.php',
        'marker' => "$MARK load (cli)",
        'anchor' => "require __DIR__ . '/configs/cli_send.php';\n",
        'mode' => 'after',
        'text' => "require_once __DIR__ . '/configs/jdy2_billing.php'; // $MARK load (cli)\n",
    ],
    [
        // 定时发送：表单提醒作业按作业号、周期任务按这一轮的起跑分钟做幂等键（jdy2_billing_cron_key）
        'file' => 'sendcompanymessage.php',
        'marker' => "$MARK messages (cron)",
        'anchor' => "    \$sendstyle = crontab_sendstyle_list(isset(\$arr['sendstyle']) ? \$arr['sendstyle'] : '');\n",
        'mode' => 'before',
        'text' => "    \$jdy2Billing = jdy2_billing_consume(\$cid, 'messages', count(\$adminids), jdy2_billing_cron_key(\$cid, \$taskmessage_id, \$jobid), 0, ['ref_type' => 'taskmessage', 'ref_id' => (string)\$taskmessage_id]); // $MARK messages (cron)\n"
            . "    if (\$jdy2Billing !== null) {\n"
            . "        crontab_cli_feedback(false, 'billing_denied', [\n"
            . "            'cid' => \$cid,\n"
            . "            'taskid' => \$taskmessage_id,\n"
            . "            'job_id' => \$jobid,\n"
            . "            'billing' => \$jdy2Billing['body'],\n"
            . "            'hint' => '本月消息条数已用完（或余额不足），本轮不发',\n"
            . "        ]);\n"
            . "        exit(1);\n"
            . "    }\n",
    ],
];

$failures = [];
$writes = [];
$applied = 0;
$skipped = 0;
foreach ($patches as $p) {
    $path = $root . '/' . $p['file'];
    if (!is_file($path)) {
        $failures[] = "{$p['file']}: 文件不存在";
        continue;
    }
    $text = isset($writes[$p['file']]) ? $writes[$p['file']] : file_get_contents($path);
    $anchor = $p['anchor'];
    $insert = $p['text'];
    if (strpos($text, "\r\n") !== false) {
        $anchor = str_replace("\n", "\r\n", $anchor);
        $insert = str_replace("\n", "\r\n", $insert);
    }
    if (strpos($text, $p['marker']) !== false) {
        $skipped++;
        echo "  = 已打过  {$p['file']}  ({$p['marker']})\n";
        continue;
    }
    $count = substr_count($text, $anchor);
    if ($count !== 1) {
        $failures[] = "{$p['file']}: 锚点出现 {$count} 次，预期 1 次（{$p['marker']}）：" . json_encode(substr($p['anchor'], 0, 80), JSON_UNESCAPED_UNICODE);
        continue;
    }
    $text = $p['mode'] === 'after' ? str_replace($anchor, $anchor . $insert, $text) : str_replace($anchor, $insert . $anchor, $text);
    $writes[$p['file']] = $text;
    $applied++;
    echo "  + " . ($checkOnly ? '可以打' : '已打上') . "  {$p['file']}  ({$p['marker']})\n";
}

if (!empty($failures)) {
    fwrite(STDERR, "crontab 套餐钱包补丁有 " . count($failures) . " 处对不上，一个文件都没有改：\n");
    foreach ($failures as $f) {
        fwrite(STDERR, "  ! $f\n");
    }
    exit(1);
}
if ($checkOnly) {
    echo "check 通过：可打 {$applied} 处，已打过 {$skipped} 处\n";
    exit(0);
}

// 先放新文件再写上游文件：上游文件 require 它，顺序反了中间那一瞬会 500
$src = __DIR__ . '/billing-files';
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
foreach ($writes as $file => $text) {
    if (file_put_contents($root . '/' . $file, $text) === false) {
        fwrite(STDERR, "写入失败：$file\n");
        exit(1);
    }
}

// 连接配置：jdy2.conf 是 shell 键值文件（KEY=value / KEY="value"），这里只读两个键，不执行它
$conf = [];
if (is_file($confPath) && is_readable($confPath)) {
    foreach (file($confPath, FILE_IGNORE_NEW_LINES) as $line) {
        if (preg_match('/^\s*(?:export\s+)?(JDY2_BILLING_PORT|JDY2_BILLING_INTERNAL_TOKEN|JDY2_BILLING_URL)=(.*)$/', $line, $m)) {
            $v = trim($m[2]);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) {
                $v = substr($v, 1, -1);
            }
            $conf[$m[1]] = $v;
        }
    }
}
foreach (['JDY2_BILLING_PORT', 'JDY2_BILLING_INTERNAL_TOKEN', 'JDY2_BILLING_URL'] as $k) {
    $e = getenv($k);
    if ($e !== false && $e !== '') {
        $conf[$k] = $e;
    }
}
$token = isset($conf['JDY2_BILLING_INTERNAL_TOKEN']) ? $conf['JDY2_BILLING_INTERNAL_TOKEN'] : '';
$port = isset($conf['JDY2_BILLING_PORT']) && ctype_digit($conf['JDY2_BILLING_PORT']) ? $conf['JDY2_BILLING_PORT'] : '9225';
$url = isset($conf['JDY2_BILLING_URL']) && $conf['JDY2_BILLING_URL'] !== '' ? $conf['JDY2_BILLING_URL'] : "http://127.0.0.1:$port";
$cfgFile = $root . '/configs/jdy2_billing_config.php';
if ($token === '') {
    echo "  ~ 没有 JDY2_BILLING_INTERNAL_TOKEN：不生成 configs/jdy2_billing_config.php（crontab 侧 billing 检查全部放行）\n";
} else {
    $php = "<?php\n// jdy2：由 server/crontab-patches/billing-apply-patches.php 生成，别手改。含内部口令，权限 640。\nreturn "
        . var_export(['url' => $url, 'token' => $token, 'runtime_dir' => $root . '/runtime/jdy2-billing'], true) . ";\n";
    $tmp = $cfgFile . '.tmp';
    $old = umask(0027);
    $okw = file_put_contents($tmp, $php) !== false && chmod($tmp, 0640) && rename($tmp, $cfgFile);
    umask($old);
    if (!$okw) {
        fwrite(STDERR, "写入失败：configs/jdy2_billing_config.php\n");
        exit(1);
    }
    echo "  + 已生成  configs/jdy2_billing_config.php（url={$url}，口令已写入，未回显）\n";
}
if (!is_dir($root . '/runtime/jdy2-billing')) {
    @mkdir($root . '/runtime/jdy2-billing', 0775, true);
}

echo "crontab 套餐钱包补丁：新打 {$applied} 处，已打过 {$skipped} 处\n";
exit(0);
