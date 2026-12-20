<?php
/*
 * jdy2 日志中心：root 跑的系统日志摘要器 + 分区维护 / 归档（X1：A3 LG5 / LG8；契约 product/23 X1、E4）。
 * 由 server/34-log-digest.sh 安装到 /opt/jdy2/bin/log-digest.php（root:root 0700），/etc/cron.d/jdy2-log-digest 调用；别手改。
 *
 *   php log-digest.php digest      每 5 分钟：文件日志增量摘要（Laravel / php-fpm / nginx）→ sys_digest、jdy2_guard → security_events，
 *                                   cronwrap 记账 → job_runs，健康探测 / 磁盘 / 证书 / 积压 → health_checks（都经写入口投递，来源 log-digest）
 *   php log-digest.php tail        每分钟：白名单日志的「最近 200 行」脱敏快照 → /opt/jdy2/run/logtail/<key>.txt（0640 root:nginx）
 *   php log-digest.php maint [partitions|grants|archive|retention|all]
 *                                   每天：补月分区（root 做 DDL，运行账号没有 ALTER）、只读汇聚账号逐表逐列授权、
 *                                   过期分区导出 jsonl.gz + sha256 校验后才 DROP PARTITION（归档失败绝不 DROP）、非分区表按时间清理
 *   php log-digest.php selftest    检查配置、目录、写入口口令
 *
 * 安全约束（root 进程读 web 进程可写的位置）：
 *  - 只读白名单路径（固定前缀 + 文件名模式），不接受任何外部传入的路径；hardsys 不碰。
 *  - 打开文件：lstat 必须是普通文件且只有 1 个硬链接 → fopen → fstat 的 dev/ino 与 lstat 一致 → realpath 仍在白名单前缀下且指向同一个 inode；
 *    任何一步不符（符号链接、换文件、上级目录被换成链接）都跳过。
 *  - nginx 可写的 cronwrap 目录：先 rename 进 root 0700 的工作目录再读，读之前再 lstat。
 *  - 一切写进日志库 / 快照的文本都先脱敏（口令、令牌、验证码、JWT、手机号、邮箱、证件、卡号、长十六进制），SQL 语句整段去掉。
 *  - 口令只从 jdy2.conf 读 JDY2_LOG_TOKEN_LOG_DIGEST（只解析白名单键），不打印、不进命令行。
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', 'stderr');
date_default_timezone_set('UTC');
umask(077);

const SERVICE_NAME = 'log-digest';
const BUCKET_SECONDS = 300;
const FIRST_SEEN_BACKLOG = 262144;      // 第一次见到的文件只看最后 256KB
const MAX_READ_PER_FILE = 33554432;     // 每个文件每轮最多读 32MB
const TAIL_LINES = 200;
const TAIL_READ_BYTES = 131072;

// ---------------------------------------------------------------------------------------------------------
// 路径（测试时可用 JDY2_DIGEST_ROOT=/tmp/jdy2-X1/... 把所有路径挪到临时根下；只接受 /tmp/jdy2- 开头）
// ---------------------------------------------------------------------------------------------------------
$ROOT = '';
$envRoot = getenv('JDY2_DIGEST_ROOT');
if (is_string($envRoot) && $envRoot !== '') {
    if (! preg_match('#^/tmp/jdy2-[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$#', $envRoot)) {
        fwrite(STDERR, "JDY2_DIGEST_ROOT 只能指向 /tmp/jdy2-*\n");
        exit(2);
    }
    $ROOT = rtrim($envRoot, '/');
}
define('ROOT', $ROOT);
define('J', ROOT.'/opt/jdy2');
define('CONF_FILE', J.'/jdy2.conf');
define('STATE_DIR', J.'/run/log-digest');
define('CW_DIR_NGINX', J.'/run/cronwrap');
define('CW_DIR_ROOT', J.'/run/cronwrap-root');
define('TAIL_DIR', J.'/run/logtail');
define('ARCHIVE_DIR', J.'/backup/logs');
define('SPEC_FILE', J.'/bin/log-sync-sources.json');
define('LOG_DB', (static function (): string {
    $o = getenv('JDY2_DIGEST_LOG_DB');

    return is_string($o) && preg_match('/^jdy2_tmp_x1[a-z0-9_]*$/', $o) ? $o : 'jdy2_log';
})());
define('READER_USER', (static function (): string {
    $o = getenv('JDY2_DIGEST_READER_USER');

    return is_string($o) && preg_match('/^jdy2_tmp_x1[a-z0-9_]*$/', $o) ? $o : 'jdy2_log_reader';
})());
define('DB_PREFIX', 'jdy2_');

/** 允许读取的真实路径前缀（realpath 之后比对）。hardsys / hs 永远排除 */
function allowed_real(string $real): bool
{
    if (preg_match('#/(hardsys|jdy2-hs|jdy2-hardsys)#', $real)) {
        return false;
    }
    foreach ([J.'/', ROOT.'/var/log/nginx/', ROOT.'/var/log/php-fpm/'] as $p) {
        if (str_starts_with($real, $p)) {
            return ! str_starts_with($real, J.'/backup') && ! str_starts_with($real, J.'/keys') && ! str_starts_with($real, J.'/jdy2.conf')
                && ! str_starts_with($real, J.'/ssl') && ! str_starts_with($real, J.'/git') && ! str_starts_with($real, J.'/run/');
        }
    }

    return in_array($real, [ROOT.'/var/log/php8.3-fpm.log', ROOT.'/var/log/jdy2-backup.log'], true);
}

// ---------------------------------------------------------------------------------------------------------
// 小工具
// ---------------------------------------------------------------------------------------------------------
function say(string $m): void
{
    fwrite(STDOUT, '['.gmdate('Y-m-d\TH:i:s\Z').'] '.$m."\n");
}

function warn(string $m): void
{
    fwrite(STDERR, '['.gmdate('Y-m-d\TH:i:s\Z').'] WARN '.$m."\n");
}

/** jdy2.conf 只解析白名单键（KEY=VALUE，不执行任何 shell） @return array<string, string> */
function conf(): array
{
    static $c = null;
    if ($c !== null) {
        return $c;
    }
    $c = [];
    $raw = @file_get_contents(CONF_FILE);
    if (! is_string($raw)) {
        return $c;
    }
    foreach (preg_split('/\R/', $raw) as $line) {
        if (preg_match('/^(JDY2_LOG_TOKEN_LOG_DIGEST|JDY2_LOG_PORT|JDY2_LOG_PARTITION_MONTHS_AHEAD|JDY2_LOG_RETAIN_[A-Z_]+|JDY2_LOG_DIGEST_SLOW_MS)=(.*)$/', $line, $m)) {
            $v = trim($m[2]);
            if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[-1] === $v[0]) {
                $v = substr($v, 1, -1);
            }
            $c[$m[1]] = $v;   // 后出现的覆盖前面的（与 load_conf 一致）
        }
    }

    return $c;
}

function conf_int(string $k, int $def, int $min, int $max): int
{
    $v = conf()[$k] ?? '';

    return ctype_digit($v) ? max($min, min($max, (int) $v)) : $def;
}

/**
 * jdy2-admin: FD4 安全修复（P1）：root 只在「自己独占」的目录里建 / 写文件。
 * 目录本身和它的父目录都必须是真目录、属主 root、组 / 其他不可写（生产；ROOT 指向 /tmp/jdy2-* 的测试根时不查属主）。
 * 否则 nginx 若拿到 /opt/jdy2/run 的写权限，就能把 logtail 等目录换成自己的、预埋符号链接让 root 写任意文件。
 */
function dir_root_only(string $dir): bool
{
    if (ROOT !== '') {
        return ! is_link($dir);   // 测试根（/tmp/jdy2-*）：不查属主
    }
    $st = @lstat($dir);
    if ($st === false || ($st['mode'] & 0170000) !== 0040000) {
        return false;
    }

    return $st['uid'] === 0 && ($st['mode'] & 0022) === 0;
}

function ensure_dir(string $dir, int $mode): bool
{
    if (is_link($dir)) {
        warn("拒绝使用符号链接目录 {$dir}");

        return false;
    }
    if (! dir_root_only(dirname($dir))) {
        warn("拒绝使用 {$dir}：上级目录不是 root 独占（属主须为 root、组 / 其他不可写；先跑 harden.sh）");

        return false;
    }
    if (! is_dir($dir) && ! @mkdir($dir, $mode, true)) {
        return false;
    }
    $st = @lstat($dir);
    if ($st === false || ($st['mode'] & 0170000) !== 0040000 || (ROOT === '' && $st['uid'] !== 0)) {
        warn("拒绝使用 {$dir}：不是 root 属主的真目录");

        return false;
    }
    @chmod($dir, $mode);

    return dir_root_only($dir);
}

function write_atomic(string $path, string $content, int $mode, ?string $group = null): bool
{
    if (! dir_root_only(dirname($path))) {
        warn('拒绝写入 '.$path.'：目录不是 root 独占');

        return false;
    }
    $tmp = $path.'.tmp-'.getmypid();
    if (is_link($tmp) || file_exists($tmp)) {
        @unlink($tmp);   // 目录 root 独占，残留只可能是上次崩溃留下的
    }
    $fh = @fopen($tmp, 'xb');   // O_CREAT|O_EXCL：已存在（含悬空符号链接）一律失败，不跟链接
    if ($fh === false) {
        return false;
    }
    $ok = @fwrite($fh, $content) === strlen($content);
    @fclose($fh);
    if (! $ok) {
        @unlink($tmp);

        return false;
    }
    @chmod($tmp, $mode);
    if ($group !== null && ROOT === '') {
        @chgrp($tmp, $group);
    }

    return @rename($tmp, $path);
}

/** @return array<string, mixed> */
function load_json(string $path): array
{
    $raw = is_file($path) && ! is_link($path) ? @file_get_contents($path) : false;
    $j = is_string($raw) ? json_decode($raw, true) : null;

    return is_array($j) ? $j : [];
}

// ---------------------------------------------------------------------------------------------------------
// 脱敏（与 log-service App\Log\Sanitizer 同口径，另加邮箱 / 证件 / 卡号 / 长十六进制 / SQL 去除；入库时 log-service 还会再过一遍）
// ---------------------------------------------------------------------------------------------------------
function scrub(string $s, int $max = 500): string
{
    $s = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s);
    if (! mb_check_encoding($s, 'UTF-8')) {
        $s = mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    }
    // SQL 语句整段去掉（Laravel QueryException 会把带值的 SQL 拼进消息）
    $s = (string) preg_replace('/\((?:Connection: [^,]{0,40}, )?SQL: .*?\)(?=\s|$|")/s', '(SQL omitted)', $s);
    $s = (string) preg_replace('/\bSQL: (select|insert|update|delete|replace|alter|create|drop)\b.*$/is', 'SQL: (omitted)', $s);
    $s = (string) preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/=|-]+/i', 'Bearer [REDACTED]', $s);
    // "password":"…" / "access_token": "…"（JSON 形状）
    $s = (string) preg_replace('/("[A-Za-z0-9_-]*(?:pass(?:word|wd)?|pwd|secret|token|authori[sz]ation|cookie|api[-_]?key|private[-_]?key|access[-_]?key|signature|captcha|otp|ticket|sms_?code|verify_?code|verification_?code|credential|session[-_]?(?:id|key))"\s*:\s*)("(?:[^"\\\\]|\\\\.)*"|[^,}\s]+)/i', '$1"[REDACTED]"', $s);
    // password=… / x-api-key: … / ?token=… / &sign=… / code=…（键值形状）
    $s = (string) preg_replace('/\b((?:pass(?:word|wd)?|pwd|[a-z_-]*token|secret|api[-_]?key|access[-_]?key|private[-_]?key|sms_?code|verify_?code|verification_?code|captcha|ticket|signature|sign|cookie|authorization)\s*[=:]\s*)[^\s&"\',;]+/i', '$1[REDACTED]', $s);
    // URL 查询串里的一次性码 / 签名（微信 code、state、ticket…）
    $s = (string) preg_replace('/([?&](?:code|state|ticket|sign|signature|key|auth|sid)=)[^&\s"\'#]+/i', '$1[REDACTED]', $s);
    $s = (string) preg_replace('/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*/', '[REDACTED]', $s);
    $s = (string) preg_replace('/(?<![A-Za-z0-9])[A-Fa-f0-9]{40,}(?![A-Za-z0-9])/', '[HEX]', $s);
    $s = (string) preg_replace('/(?<![A-Za-z0-9\/._-])[A-Za-z0-9_+-]{48,}={0,2}(?![A-Za-z0-9\/._-])/', '[REDACTED]', $s);
    // 证件号（18 位）、卡号（16–19 位）、手机号、邮箱
    $s = (string) preg_replace('/(?<!\d)(\d{6})\d{8}(\d{3}[\dXx])(?![\dA-Za-z])/', '$1********$2', $s);
    $s = (string) preg_replace('/(?<!\d)(\d{4})\d{8,11}(\d{4})(?!\d)/', '$1********$2', $s);
    $s = (string) preg_replace('/(?<!\d)(?:\+?86[-\s]?)?(1[3-9]\d)[-\s]?\d{4}[-\s]?(\d{4})(?!\d)/', '$1****$2', $s);
    $s = (string) preg_replace('/(?<![A-Za-z0-9._%+-])([A-Za-z0-9])[A-Za-z0-9._%+-]*@([A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,})/', '$1***@$2', $s);
    $s = trim($s);

    return mb_strlen($s) > $max ? mb_substr($s, 0, $max) : $s;
}

/** 消息指纹：去掉引号内容、数字、uuid、十六进制，压空白 */
function normalize_msg(string $m): string
{
    $m = (string) preg_replace('/"(?:[^"\\\\]|\\\\.)*"/', '"?"', $m);
    $m = (string) preg_replace("/'(?:[^'\\\\]|\\\\.)*'/", "'?'", $m);
    $m = (string) preg_replace('/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i', '{uuid}', $m);
    $m = (string) preg_replace('/\b0x[0-9a-f]+\b/i', '{hex}', $m);
    $m = (string) preg_replace('/\b[0-9a-f]{16,}\b/i', '{hex}', $m);
    $m = (string) preg_replace('/\d+/', '{n}', $m);
    $m = (string) preg_replace('/\s+/', ' ', $m);

    return mb_substr(trim($m), 0, 300);
}

/** URL 路径归一：去查询串、数字段 / 长十六进制段换占位 */
function normalize_path(string $uri): string
{
    $p = explode('?', $uri, 2)[0];
    $p = (string) preg_replace('#/\d+(?=/|$)#', '/{n}', $p);
    $p = (string) preg_replace('#/[0-9A-Za-z_-]{20,}(?=/|$)#', '/{id}', $p);

    return mb_substr($p, 0, 160);
}

// ---------------------------------------------------------------------------------------------------------
// 安全打开文件（见文件头「安全约束」）
// ---------------------------------------------------------------------------------------------------------
/** @return array{0: resource, 1: array<string, int>}|null */
function safe_open(string $path)
{
    $l = @lstat($path);
    if ($l === false || ($l['mode'] & 0170000) !== 0100000 || $l['nlink'] > 1) {
        return null;
    }
    $fh = @fopen($path, 'rb');
    if ($fh === false) {
        return null;
    }
    $f = fstat($fh);
    $real = realpath($path);
    $l2 = $real !== false ? @lstat($real) : false;
    if ($f === false || $f['dev'] !== $l['dev'] || $f['ino'] !== $l['ino'] || $real === false || ! allowed_real($real)
        || $l2 === false || $l2['ino'] !== $f['ino'] || $l2['dev'] !== $f['dev']) {
        fclose($fh);

        return null;
    }

    return [$fh, $f];
}

// ---------------------------------------------------------------------------------------------------------
// 文件清单（白名单）
// ---------------------------------------------------------------------------------------------------------
/** Laravel 日志目录 → 服务名 @return array<string, string> dir => service */
function laravel_dirs(): array
{
    $out = [];
    foreach (glob(J.'/*/storage/logs', GLOB_ONLYDIR) ?: [] as $d) {
        $svc = basename(dirname(dirname($d)));
        if (preg_match('/^(hardsys|hs.*|bridge.*)$/', $svc)) {
            continue;
        }
        $out[$d] = preg_replace('/-service$/', '', $svc);
    }
    if (is_dir(J.'/newcube/backend/storage/logs')) {
        $out[J.'/newcube/backend/storage/logs'] = 'gateway';
    }
    foreach (glob(J.'/newcube/services/*/storage/logs', GLOB_ONLYDIR) ?: [] as $d) {
        $out[$d] = preg_replace('/-service$/', '', basename(dirname(dirname($d))));
    }
    foreach ($out as $d => $svc) {
        if (! preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/', (string) $svc) || preg_match('/^(hardsys|hs|bridge)/', (string) $svc) || preg_match('#/(hardsys|bridge)#', $d)) {
            unset($out[$d]);
        }
    }

    return $out;
}

/**
 * 摘要要读的文件。
 *
 * @return list<array{path: string, service: string, type: string}>
 */
function digest_files(): array
{
    $files = [];
    $since = time() - 2 * 86400;
    foreach (laravel_dirs() as $dir => $svc) {
        foreach (glob($dir.'/laravel*.log') ?: [] as $f) {
            if (@filemtime($f) >= $since) {
                $files[] = ['path' => $f, 'service' => $svc, 'type' => 'laravel'];
            }
        }
    }
    foreach (glob(ROOT.'/var/log/nginx/jdy2-*.access.log') ?: [] as $f) {
        if (preg_match('#/jdy2-([a-z0-9_-]+)\.access\.log$#', $f, $m) && ! preg_match('/^(hs|hardsys|bridge)/', $m[1])) {
            $files[] = ['path' => $f, 'service' => 'nginx-'.$m[1], 'type' => 'nginx-access'];
        }
    }
    foreach (glob(ROOT.'/var/log/nginx/jdy2-*.error.log') ?: [] as $f) {
        if (preg_match('#/jdy2-([a-z0-9_-]+)\.error\.log$#', $f, $m) && ! preg_match('/^(hs|hardsys|bridge)/', $m[1])) {
            $files[] = ['path' => $f, 'service' => 'nginx-'.$m[1], 'type' => 'nginx-error'];
        }
    }
    foreach (glob(ROOT.'/var/log/php-fpm/jdy2-*.log') ?: [] as $f) {
        if (preg_match('#/jdy2-([a-z0-9_-]+?)-(error|slow)\.log$#', $f, $m) && ! preg_match('/^(hs|hardsys|bridge)/', $m[1])) {
            $files[] = ['path' => $f, 'service' => 'fpm-'.$m[1], 'type' => 'fpm-'.$m[2]];
        }
    }
    if (is_file(ROOT.'/var/log/php8.3-fpm.log')) {
        $files[] = ['path' => ROOT.'/var/log/php8.3-fpm.log', 'service' => 'fpm-master', 'type' => 'fpm-master'];
    }

    return $files;
}

/** 「最近 N 行」快照白名单 @return array<string, array{path: string, group: string}> key => … */
function tail_files(): array
{
    $out = [];
    $since = time() - 7 * 86400;
    foreach (laravel_dirs() as $dir => $svc) {
        $latest = null;
        foreach (glob($dir.'/laravel*.log') ?: [] as $f) {
            if ($latest === null || @filemtime($f) > @filemtime($latest)) {
                $latest = $f;
            }
        }
        if ($latest !== null && @filemtime($latest) >= $since) {
            $out['laravel-'.$svc] = ['path' => $latest, 'group' => 'laravel'];
        }
    }
    foreach (glob(ROOT.'/var/log/nginx/jdy2-*.error.log') ?: [] as $f) {
        if (preg_match('#/jdy2-([a-z0-9_-]+)\.error\.log$#', $f, $m) && ! preg_match('/^(hs|hardsys|bridge)/', $m[1])) {
            $out['nginx-'.$m[1].'-error'] = ['path' => $f, 'group' => 'nginx'];
        }
    }
    foreach (glob(ROOT.'/var/log/php-fpm/jdy2-*.log') ?: [] as $f) {
        if (preg_match('#/jdy2-([a-z0-9_-]+?)-(error|slow)\.log$#', $f, $m) && ! preg_match('/^(hs|hardsys|bridge)/', $m[1])) {
            $out['fpm-'.$m[1].'-'.$m[2]] = ['path' => $f, 'group' => 'php-fpm'];
        }
    }
    if (is_file(ROOT.'/var/log/php8.3-fpm.log')) {
        $out['fpm-master'] = ['path' => ROOT.'/var/log/php8.3-fpm.log', 'group' => 'php-fpm'];
    }
    // /opt/jdy2/logs：定时任务 / worker 的输出（部署、迁移、构建日志不开放）
    foreach (glob(J.'/logs/*.log') ?: [] as $f) {
        $n = basename($f, '.log');
        if (! preg_match('/^[a-z][a-z0-9_-]{1,40}$/', $n) || preg_match('/^(migrate|apply-overlay|deploy|frontend|merge|hazard|jdy2-ui|mobile-h5|docgen-deploy|docgen-fe|billing-migrate|billing-sync|config-status|hs-)|-build$|^(\d)/', $n)) {
            continue;
        }
        if (@filemtime($f) >= $since) {
            $out['cron-'.$n] = ['path' => $f, 'group' => 'cron'];
        }
    }
    if (is_file(ROOT.'/var/log/jdy2-backup.log')) {
        $out['cron-backup'] = ['path' => ROOT.'/var/log/jdy2-backup.log', 'group' => 'cron'];
    }
    foreach (array_keys($out) as $k) {
        if (! preg_match('/^[a-z0-9][a-z0-9._-]{1,63}$/', $k)) {
            unset($out[$k]);
        }
    }

    return $out;
}

// ---------------------------------------------------------------------------------------------------------
// 增量读
// ---------------------------------------------------------------------------------------------------------
/**
 * 按 inode + 偏移增量读完整行；回调每行。
 *
 * @param  array<string, mixed>  $state
 */
function read_new_lines(string $path, array &$state, callable $onLine): void
{
    $o = safe_open($path);
    if ($o === null) {
        return;
    }
    [$fh, $st] = $o;
    $size = (int) $st['size'];
    $prev = $state[$path] ?? null;
    if (is_array($prev) && ($prev['ino'] ?? null) === $st['ino'] && (int) ($prev['off'] ?? 0) <= $size) {
        $off = (int) $prev['off'];
    } elseif (is_array($prev)) {
        $off = 0;   // 轮转（新 inode）或被截断（copytruncate）：从头读
    } else {
        $off = max(0, $size - FIRST_SEEN_BACKLOG);
    }
    $end = min($size, $off + MAX_READ_PER_FILE);
    if ($end > $off) {
        fseek($fh, $off);
        $buf = (string) fread($fh, $end - $off);
        $lastNl = strrpos($buf, "\n");
        if ($lastNl !== false) {
            $chunk = substr($buf, 0, $lastNl);
            $lines = explode("\n", $chunk);
            if (! is_array($prev) && $off > 0) {
                array_shift($lines);   // 从中间开始读：第一行不完整
            }
            foreach ($lines as $line) {
                if ($line !== '') {
                    $onLine($line);
                }
            }
            $off += $lastNl + 1;
        }
        if ($end < $size && $lastNl === false) {
            $off = $end;   // 一整块都没有换行（异常大行）：跳过
        }
    }
    fclose($fh);
    $state[$path] = ['ino' => $st['ino'], 'off' => $off, 'seen' => time()];
}

// ---------------------------------------------------------------------------------------------------------
// 投递（写入口；口令与来源 log-digest 绑定）。先落 pending 再发：log-service 不在线时下一轮重投
// ---------------------------------------------------------------------------------------------------------
function queue_records(array $records): void
{
    if ($records === []) {
        return;
    }
    ensure_dir(STATE_DIR.'/pending', 0700);
    foreach (array_chunk($records, 400) as $chunk) {
        $name = STATE_DIR.'/pending/'.gmdate('YmdHis').'-'.bin2hex(random_bytes(4)).'.json';
        write_atomic($name, (string) json_encode(['records' => $chunk], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 0600);
    }
}

/** @return array{0: int, 1: string} [http 状态, 体] */
function post_ingest(string $body): array
{
    $tok = conf()['JDY2_LOG_TOKEN_LOG_DIGEST'] ?? '';
    if ($tok === '' || preg_match('/[\r\n]/', $tok)) {
        return [0, 'no token'];
    }
    $port = conf_int('JDY2_LOG_PORT', 9231, 1, 65535);
    $override = getenv('JDY2_DIGEST_LOG_URL');
    $url = is_string($override) && preg_match('#^http://127\.0\.0\.1:194\d\d$#', $override) ? $override : "http://127.0.0.1:{$port}";
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/json\r\nAccept: application/json\r\nX-Log-Internal-Token: {$tok}\r\nX-Service-Name: ".SERVICE_NAME."\r\n",
        'content' => $body,
        'timeout' => 15,
        'ignore_errors' => true,
    ]]);
    $resp = @file_get_contents($url.'/api/v1/internal/log/ingest', false, $ctx);
    $status = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $status = (int) $m[1];
        }
    }

    return [$status, is_string($resp) ? $resp : ''];
}

function flush_pending(): void
{
    $dir = STATE_DIR.'/pending';
    $files = glob($dir.'/*.json') ?: [];
    sort($files);
    $sent = 0;
    foreach ($files as $f) {
        if (is_link($f)) {
            @unlink($f);

            continue;
        }
        if (@filemtime($f) < time() - 3 * 86400) {
            warn('pending 超过 3 天，丢弃：'.basename($f));
            @unlink($f);

            continue;
        }
        [$status, $body] = post_ingest((string) @file_get_contents($f));
        if ($status === 200) {
            $j = json_decode($body, true);
            $rej = is_array($j['data']['rejected'] ?? null) ? count($j['data']['rejected']) : 0;
            if ($rej > 0) {
                warn("写入口拒收 {$rej} 条（".implode(',', array_unique(array_map(static fn ($x) => (string) ($x['reason'] ?? '?'), $j['data']['rejected']))).'）');
            }
            @unlink($f);
            $sent++;
        } elseif (in_array($status, [413, 422], true)) {
            ensure_dir(STATE_DIR.'/bad', 0700);
            @rename($f, STATE_DIR.'/bad/'.basename($f));
            warn("整批被拒（HTTP {$status}），隔离到 bad/：".basename($f));
        } else {
            warn("投递失败（HTTP {$status}），留到下一轮");
            break;
        }
    }
    if ($sent > 0) {
        say("投递 {$sent} 批");
    }
}

// ---------------------------------------------------------------------------------------------------------
// digest：文件摘要 + 任务 + 健康
// ---------------------------------------------------------------------------------------------------------
function cmd_digest(): int
{
    ensure_dir(STATE_DIR, 0700);
    $bucketTs = intdiv(time(), BUCKET_SECONDS) * BUCKET_SECONDS;
    $bucketIso = gmdate('Y-m-d\TH:i:s\Z', $bucketTs);
    $slowMs = conf_int('JDY2_LOG_DIGEST_SLOW_MS', 3000, 200, 600000);
    $state = load_json(STATE_DIR.'/offsets.json');
    $files = $state['files'] ?? [];
    $agg = [];      // key => [service, file_key, level, msg-normalized, count, sample]
    $guard = [];    // type => [count, ips, paths]
    $add = static function (string $service, string $fileKey, string $level, string $norm, string $sample) use (&$agg): void {
        $sig = sha1($service.'|'.$level.'|'.$norm);
        if (! isset($agg[$sig])) {
            $agg[$sig] = ['service' => $service, 'file_key' => $fileKey, 'level' => $level, 'signature' => $sig, 'count' => 0, 'sample' => scrub($sample, 500)];
        }
        $agg[$sig]['count']++;
    };
    $reqStats = [];   // nginx 站点 => [total, 5xx, slow]

    foreach (digest_files() as $f) {
        $svc = $f['service'];
        $type = $f['type'];
        $slowEntry = null;
        read_new_lines($f['path'], $files, static function (string $line) use ($svc, $type, $slowMs, $add, &$guard, &$reqStats, &$slowEntry): void {
            switch ($type) {
                case 'laravel':
                    if (! preg_match('/^\[[^\]]{10,40}\] [A-Za-z0-9_-]+\.(EMERGENCY|ALERT|CRITICAL|ERROR|WARNING): (.*)$/', $line, $m)) {
                        return;
                    }
                    $level = strtolower($m[1]);
                    $msg = $m[2];
                    $head = (string) preg_split('/ (?=[\{\[]")/', $msg, 2)[0];
                    $head = (string) preg_replace('/(\s+(\[\]|\{\}))+\s*$/', '', $head);
                    if (preg_match('/^(jdy2_[a-z]+\.[a-z0-9_]+)\b/', $head, $g)) {
                        $gt = $g[1];
                        // 网关 Jdy2AuditTap 已把 platform_route_denied 记成安全事件，这里不重复
                        if ((str_starts_with($gt, 'jdy2_guard.') || str_ends_with($gt, '_denied')) && $gt !== 'jdy2_guard.platform_route_denied') {
                            $ctx = preg_match('/\{.*\}/', (string) substr($msg, strlen($head)), $cm) ? json_decode($cm[0], true) : null;
                            $guard[$gt]['count'] = ($guard[$gt]['count'] ?? 0) + 1;
                            $ip = is_array($ctx) && is_string($ctx['ip'] ?? null) && filter_var($ctx['ip'], FILTER_VALIDATE_IP) ? $ctx['ip'] : null;
                            if ($ip !== null && count($guard[$gt]['ips'] ?? []) < 5) {
                                $guard[$gt]['ips'][$ip] = true;
                            }
                            $path = is_array($ctx) && is_string($ctx['path'] ?? null) ? normalize_path($ctx['path']) : null;
                            if ($path !== null && count($guard[$gt]['paths'] ?? []) < 3) {
                                $guard[$gt]['paths'][$path] = true;
                            }
                        }
                        $add($svc, 'laravel', $level, $gt, $head);

                        return;
                    }
                    $add($svc, 'laravel', $level, normalize_msg($head), $head);

                    return;
                case 'nginx-access':
                    $site = substr($svc, 6);
                    if (preg_match('/^\S+ \S+ "(\S+) (\S+)[^"]*" (\d{3}) \S+ "[^"]*" "[^"]*"(?: xff="[^"]*")? rt=([\d.]+)/', $line, $m)) {
                        [, $method, $uri, $status, $rt] = $m;
                    } elseif (preg_match('/^\S+ \S+ \S+ \[[^\]]+\] "(\S+) (\S+)[^"]*" (\d{3}) /', $line, $m)) {
                        [, $method, $uri, $status] = $m;
                        $rt = null;
                    } else {
                        return;
                    }
                    $reqStats[$site]['total'] = ($reqStats[$site]['total'] ?? 0) + 1;
                    $p = normalize_path($uri);
                    $method = preg_match('/^[A-Z]{3,7}$/', $method) ? $method : 'OTHER';
                    if ((int) $status >= 500) {
                        $reqStats[$site]['5xx'] = ($reqStats[$site]['5xx'] ?? 0) + 1;
                        $add($svc, 'nginx-access', 'http5xx', "{$method} {$p} {$status}", "{$method} {$p} {$status}".($rt !== null ? " rt={$rt}" : ''));
                    }
                    if ($rt !== null && (float) $rt * 1000 >= $slowMs) {
                        $reqStats[$site]['slow'] = ($reqStats[$site]['slow'] ?? 0) + 1;
                        $add($svc, 'nginx-access', 'slow', "{$method} {$p}", "{$method} {$p} {$status} rt={$rt}");
                    }

                    return;
                case 'nginx-error':
                    if (! preg_match('/^\d{4}\/\d\d\/\d\d \d\d:\d\d:\d\d \[(emerg|alert|crit|error|warn)\] \d+#\d+: (?:\*\d+ )?(.*)$/', $line, $m)) {
                        return;
                    }
                    $level = ['emerg' => 'emergency', 'crit' => 'critical', 'warn' => 'warning'][$m[1]] ?? $m[1];
                    $msg = (string) preg_replace('/, (client|server|upstream|host|referrer): .*$/', '', $m[2]);
                    $req = preg_match('/request: "(\S+) (\S+)/', $m[2], $rm) ? ' '.$rm[1].' '.normalize_path($rm[2]) : '';
                    $add($svc, 'nginx-error', $level, normalize_msg($msg), $msg.$req);

                    return;
                case 'fpm-error':
                    if (! preg_match('/PHP (Fatal error|Parse error|Warning|Recoverable fatal error):\s+(.*)$/', $line, $m)) {
                        return;
                    }
                    $level = $m[1] === 'Warning' ? 'warning' : 'error';
                    $add($svc, 'fpm-error', $level, normalize_msg($m[2]), $m[1].': '.$m[2]);

                    return;
                case 'fpm-master':
                    if (! preg_match('/^\[[^\]]+\] (WARNING|ERROR|ALERT|EMERGENCY): (?:\[pool ([a-z0-9_-]+)\] )?(.*)$/', $line, $m)) {
                        return;
                    }
                    $pool = isset($m[2]) && $m[2] !== '' ? 'fpm-'.preg_replace('/^jdy2-/', '', $m[2]) : 'fpm-master';
                    if (preg_match('/^fpm-(hs|hardsys|bridge)/', $pool)) {
                        return;
                    }
                    // 子进程 stderr 转发的 WARNING 量大且是应用自己的输出：归到 warning 不升级
                    $add($pool, 'fpm-master', strtolower($m[1]), normalize_msg($m[3]), $m[3]);

                    return;
                case 'fpm-slow':
                    if (preg_match('/^\[[^\]]+\]\s+\[pool ([a-z0-9_-]+)\] pid \d+$/', $line)) {
                        $slowEntry = ['script' => null];

                        return;
                    }
                    if (is_array($slowEntry) && preg_match('/^script_filename = (\S+)/', $line, $m)) {
                        $slowEntry['script'] = $m[1];

                        return;
                    }
                    if (is_array($slowEntry) && preg_match('/^\[0x[0-9a-f]+\] (\S+) (\S+)$/', $line, $m)) {
                        $top = $m[1].' '.preg_replace('#^.*/(vendor|app|src)/#', '$1/', $m[2]);
                        $script = (string) ($slowEntry['script'] ?? '-');
                        $add($svc, 'fpm-slow', 'slow', normalize_msg($script.' '.$top), 'script='.$script.' top='.$top);
                        $slowEntry = null;
                    }

                    return;
            }
        });
    }
    // 消失的文件不再跟踪
    foreach (array_keys($files) as $p) {
        if (! is_string($p) || ! file_exists($p)) {
            unset($files[$p]);
        }
    }

    $records = [];
    foreach ($agg as $a) {
        $records[] = [
            'kind' => 'digest', 'source_id' => 'd:'.$bucketTs.':'.substr($a['signature'], 0, 24).':'.bin2hex(random_bytes(3)),
            'at' => $bucketIso, 'service' => $a['service'], 'file_key' => $a['file_key'], 'level' => $a['level'],
            'signature' => $a['signature'], 'count' => $a['count'], 'sample' => $a['sample'],
        ];
    }
    foreach ($reqStats as $site => $st) {
        $sig = sha1('req|nginx-'.$site);
        $records[] = [
            'kind' => 'digest', 'source_id' => 'd:'.$bucketTs.':req:'.$site.':'.bin2hex(random_bytes(3)), 'at' => $bucketIso,
            'service' => 'nginx-'.$site, 'file_key' => 'nginx-access', 'level' => 'req', 'signature' => $sig, 'count' => max(1, (int) ($st['total'] ?? 0)),
            'sample' => sprintf('requests=%d 5xx=%d slow=%d', $st['total'] ?? 0, $st['5xx'] ?? 0, $st['slow'] ?? 0),
        ];
    }
    foreach ($guard as $gt => $g) {
        $records[] = [
            'kind' => 'security', 'source_id' => 'g:'.$bucketTs.':'.$gt.':'.bin2hex(random_bytes(3)), 'at' => $bucketIso,
            'type' => substr($gt, 0, 48), 'severity' => ($g['count'] ?? 0) >= 50 ? 'medium' : 'low',
            'detail' => ['count' => $g['count'] ?? 0, 'window_minutes' => BUCKET_SECONDS / 60, 'ips' => array_keys($g['ips'] ?? []), 'paths' => array_keys($g['paths'] ?? [])],
        ];
    }
    $records = array_merge($records, collect_jobs($bucketTs), health_probes());
    // 先落 pending（含偏移推进前的数据），再推进偏移：崩在中间最多重复一批（source_id 带随机后缀，按桶聚合查询时求和）
    queue_records($records);
    write_atomic(STATE_DIR.'/offsets.json', (string) json_encode(['files' => $files, 'updated_at' => gmdate('c')]), 0600);
    flush_pending();
    say(sprintf('digest：%d 个文件，摘要 %d 条，请求统计 %d 个站点，安全事件 %d 条，合计 %d 条记录', count(digest_files()), count($agg), count($reqStats), count($guard), count($records)));

    return 0;
}

/**
 * cronwrap 记账 → job_runs。成功的同一任务一轮合成一行，失败逐条。
 *
 * @return list<array<string, mixed>>
 */
function collect_jobs(int $bucketTs): array
{
    $work = STATE_DIR.'/work';
    if (! ensure_dir($work, 0700)) {
        return [];
    }
    $nowMin = gmdate('YmdHi');
    foreach ([CW_DIR_ROOT => 'r', CW_DIR_NGINX => 'n'] as $dir => $tag) {
        if (! is_dir($dir) || is_link($dir)) {
            continue;
        }
        foreach (scandir($dir) ?: [] as $n) {
            if (! preg_match('/^runs-(\d{12})-(\d{1,10})\.jsonl$/', $n, $m) || $m[1] >= $nowMin) {
                continue;   // 当前这一分钟的文件还在写
            }
            @rename($dir.'/'.$n, $work.'/'.$tag.'-'.$n);
        }
    }
    $okRuns = [];
    $records = [];
    $pwCache = [];
    foreach (scandir($work) ?: [] as $n) {
        if (! preg_match('/^([rn])-runs-\d{12}-(\d{1,10})\.jsonl$/', $n, $m)) {
            continue;
        }
        $path = $work.'/'.$n;
        $l = @lstat($path);
        if ($l === false || ($l['mode'] & 0170000) !== 0100000 || $l['nlink'] > 1 || $l['size'] > 4 * 1024 * 1024) {
            @unlink($path);

            continue;
        }
        $owner = (int) $l['uid'];
        // nginx 目录里的文件不可能是 root 的任务（root 只写 cronwrap-root）
        if ($m[1] === 'n' && $owner === 0) {
            @unlink($path);

            continue;
        }
        if (! isset($pwCache[$owner])) {
            $pw = function_exists('posix_getpwuid') ? posix_getpwuid($owner) : false;
            $pwCache[$owner] = is_array($pw) && preg_match('/^[a-z0-9_-]{1,16}$/', (string) $pw['name']) ? (string) $pw['name'] : 'uid'.$owner;
        }
        $user = $pwCache[$owner];
        foreach (explode("\n", (string) @file_get_contents($path)) as $line) {
            $j = $line !== '' ? json_decode($line, true) : null;
            if (! is_array($j) || ! is_string($j['job'] ?? null) || ! preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/', $j['job'])
                || ! is_int($j['s'] ?? null) || ! is_int($j['e'] ?? null) || ! is_int($j['rc'] ?? null)) {
                continue;
            }
            $job = $j['job'];
            $s = $j['s'];
            $e = max($s, $j['e']);
            $rc = max(-1, min(255, $j['rc']));
            $dur = min(7 * 86400000, $e - $s);
            // rc=0，或 cronwrap -k 标的「锁被占、本轮跳过」：都算正常
            if ($rc === 0 || ($j['skip'] ?? 0) === 1) {
                $k = $job.'|'.$user;
                $okRuns[$k] ??= ['job' => $job, 'user' => $user, 'runs' => 0, 's' => $s, 'e' => $e, 'max' => 0];
                $okRuns[$k]['runs']++;
                $okRuns[$k]['s'] = min($okRuns[$k]['s'], $s);
                $okRuns[$k]['e'] = max($okRuns[$k]['e'], $e);
                $okRuns[$k]['max'] = max($okRuns[$k]['max'], $dur);

                continue;
            }
            $sample = null;
            if (is_string($j['sample'] ?? null) && $j['sample'] !== '' && strlen($j['sample']) <= 4096) {
                $raw = base64_decode($j['sample'], true);
                $sample = is_string($raw) ? scrub($raw, 1000) : null;
            }
            $records[] = [
                'kind' => 'job', 'source_id' => 'j:'.$job.':'.$s.':'.(int) ($j['pid'] ?? 0),
                'job' => $job, 'run_user' => $user, 'started_at' => $s, 'ended_at' => $e, 'exit_code' => $rc,
                'duration_ms' => $dur, 'runs' => 1, 'fails' => 1, 'error_sample' => $sample,
            ];
        }
        @unlink($path);
    }
    foreach ($okRuns as $r) {
        $records[] = [
            'kind' => 'job', 'source_id' => 'j:'.$r['job'].':ok:'.$bucketTs.':'.$r['user'].':'.bin2hex(random_bytes(3)),
            'job' => $r['job'], 'run_user' => $r['user'], 'started_at' => $r['s'], 'ended_at' => $r['e'], 'exit_code' => 0,
            'duration_ms' => $r['max'], 'runs' => $r['runs'], 'fails' => 0,
        ];
    }

    return $records;
}

/** 健康探测（本机各站点）、磁盘、证书、积压 @return list<array<string, mixed>> */
function health_probes(): array
{
    $out = [];
    $now = time();
    $mk = static function (string $target, string $kind, bool $ok, ?int $latency, ?int $value, string $detail) use ($now): array {
        return ['kind' => 'health', 'source_id' => 'h:'.$target.':'.$now.':'.bin2hex(random_bytes(2)), 'at' => $now,
            'target' => substr($target, 0, 96), 'check_kind' => $kind, 'ok' => $ok, 'latency_ms' => $latency, 'value' => $value, 'detail' => scrub($detail, 300)];
    };
    // 1) 本机 HTTP：从 nginx 站点配置里找 127.0.0.1 / 前端端口（hardsys、bridge 不探）
    $seen = [];
    foreach (glob(ROOT.'/etc/nginx/conf.d/jdy2-*.conf') ?: [] as $cf) {
        if (! preg_match('#/jdy2-([a-z0-9_-]+)\.conf$#', $cf, $m) || preg_match('/^(hs|hardsys|bridge|00-)/', $m[1])) {
            continue;
        }
        $txt = (string) @file_get_contents($cf);
        if (! preg_match_all('/^\s*listen\s+(?:127\.0\.0\.1:)?(\d{2,5})\s*;/m', $txt, $mm)) {
            continue;
        }
        foreach (array_unique($mm[1]) as $port) {
            $port = (int) $port;
            if (in_array($port, [80, 443], true) || isset($seen[$port])) {
                continue;
            }
            $seen[$port] = true;
            $code = 0;
            $t0 = microtime(true);
            foreach (['/up', '/health', '/'] as $path) {
                $code = http_get_code("http://127.0.0.1:{$port}{$path}");
                if ($code !== 404) {
                    break;
                }
            }
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $out[] = $mk("http:{$m[1]}:{$port}", 'http', $code >= 200 && $code < 400, $ms, $code, "{$path} {$code}");
        }
    }
    // 2) 磁盘（按设备去重）
    $devs = [];
    foreach (['/', J, ROOT.'/var/log', '/tmp'] as $p) {
        $st = @stat($p);
        if ($st === false || isset($devs[$st['dev']])) {
            continue;
        }
        $devs[$st['dev']] = true;
        $total = @disk_total_space($p);
        $free = @disk_free_space($p);
        if ($total > 0 && $free !== false) {
            $pct = (int) round(100 * (1 - $free / $total));
            $out[] = $mk('disk:'.($p === '' ? '/' : $p), 'disk', $pct < 90, null, $pct, sprintf('used=%d%% free=%.1fG', $pct, $free / 1073741824));
        }
    }
    // 3) 证书（只读公开证书 cert.pem，私钥不碰）
    foreach (glob(ROOT.'/etc/letsencrypt/live/*/cert.pem') ?: [] as $pem) {
        $domain = basename(dirname($pem));
        $x = @openssl_x509_parse((string) @file_get_contents($pem));
        if (! is_array($x) || ! isset($x['validTo_time_t'])) {
            $out[] = $mk('cert:'.$domain, 'cert', false, null, null, 'unreadable');

            continue;
        }
        $days = (int) floor(((int) $x['validTo_time_t'] - $now) / 86400);
        $out[] = $mk('cert:'.$domain, 'cert', $days >= 14, null, $days, 'expires '.gmdate('Y-m-d', (int) $x['validTo_time_t']));
    }
    // 4) 员工对照表：双人审核认人全靠它，每分钟重写一次；满 30 分钟没更新，这台机器上的双审会全部被拒，所以 10 分钟就报
    if (is_file(J.'/ops-service/artisan')) {
        $map = J.'/run/ops/staff-map.json';
        $j = json_decode((string) @file_get_contents($map, false, null, 0, 4194304), true);
        $mtime = (int) @filemtime($map);
        $at = is_array($j) && is_array($j['users'] ?? null) ? min($mtime, is_string($j['at'] ?? null) ? (int) strtotime($j['at']) : $mtime) : 0;   // 取早的：拷来的旧文件修改时间是新的
        $age = $at > 0 ? (int) floor(($now - $at) / 60) : null;
        // 目标名带机器名：每台各写各的，不能让正常的那台盖住坏的那台
        $out[] = $mk('staff-map:'.(preg_replace('/[^A-Za-z0-9_.-]/', '-', (string) gethostname()) ?: 'host'), 'other', $at > 0 && $now - $at <= 600 && $at - $now <= 300, null, $age,
            $at > 0 ? "age={$age}min limit=10min" : 'missing or broken');
    }
    // 5) 积压：网关审计 spool、cronwrap、本工具自己的 pending
    $spool = J.'/newcube/backend/storage/app/jdy2-log-spool';
    if (is_dir($spool)) {
        $old = 0;
        $bad = 0;
        foreach (scandir($spool) ?: [] as $n) {
            if (preg_match('/^log-\d+\.jsonl$/', $n) && @filemtime($spool.'/'.$n) < $now - 300) {
                $old++;
            }
            if (str_starts_with($n, 'bad-')) {
                $bad++;
            }
        }
        $out[] = $mk('spool:gateway-log', 'spool', $old === 0 && $bad === 0, null, $old, "stale={$old} bad={$bad}");
    }
    $pending = count(glob(STATE_DIR.'/pending/*.json') ?: []);
    $out[] = $mk('spool:log-digest', 'spool', $pending < 50, null, $pending, "pending={$pending}");

    return $out;
}

function http_get_code(string $url): int
{
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 5, 'ignore_errors' => true, 'follow_location' => 0, 'header' => "Accept: application/json\r\n"]]);
    @file_get_contents($url, false, $ctx, 0, 1024);
    $code = 0;
    foreach ($http_response_header ?? [] as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
            $code = (int) $m[1];
        }
    }

    return $code;
}

// ---------------------------------------------------------------------------------------------------------
// tail：最近 N 行脱敏快照
// ---------------------------------------------------------------------------------------------------------
function cmd_tail(): int
{
    if (! ensure_dir(TAIL_DIR, 0750)) {
        warn('建不了 '.TAIL_DIR);

        return 1;
    }
    if (ROOT === '') {
        @chgrp(TAIL_DIR, 'nginx');
    }
    ensure_dir(STATE_DIR, 0700);
    $state = load_json(STATE_DIR.'/tail-state.json');
    $index = [];
    $keep = [];
    foreach (tail_files() as $key => $t) {
        $o = safe_open($t['path']);
        if ($o === null) {
            continue;
        }
        [$fh, $st] = $o;
        $sig = $st['ino'].':'.$st['size'].':'.$st['mtime'];
        $keep[$key] = true;
        $dst = TAIL_DIR.'/'.$key.'.txt';
        if (($state[$key]['sig'] ?? null) === $sig && is_file($dst)) {
            fclose($fh);
            $index[] = $state[$key]['index'];

            continue;
        }
        $size = (int) $st['size'];
        $from = max(0, $size - TAIL_READ_BYTES);
        fseek($fh, $from);
        $buf = (string) stream_get_contents($fh, TAIL_READ_BYTES);
        fclose($fh);
        $lines = explode("\n", rtrim($buf, "\n"));
        if ($from > 0) {
            array_shift($lines);
        }
        $lines = array_slice($lines, -TAIL_LINES);
        $clean = [];
        foreach ($lines as $line) {
            $clean[] = scrub($line, 2000);
        }
        write_atomic($dst, implode("\n", $clean)."\n", 0640, 'nginx');
        $it = ['key' => $key, 'group' => $t['group'], 'lines' => count($clean), 'source_mtime' => gmdate('c', (int) $st['mtime']), 'updated_at' => gmdate('c')];
        $state[$key] = ['sig' => $sig, 'index' => $it];
        $index[] = $it;
    }
    // 白名单里没有了的快照删掉
    foreach (glob(TAIL_DIR.'/*.txt') ?: [] as $f) {
        if (! isset($keep[basename($f, '.txt')])) {
            @unlink($f);
            unset($state[basename($f, '.txt')]);
        }
    }
    usort($index, static fn ($a, $b) => strcmp((string) $a['key'], (string) $b['key']));
    write_atomic(TAIL_DIR.'/index.json', (string) json_encode(['items' => $index, 'updated_at' => gmdate('c')], JSON_UNESCAPED_SLASHES), 0640, 'nginx');
    write_atomic(STATE_DIR.'/tail-state.json', (string) json_encode($state), 0600);

    return 0;
}

// ---------------------------------------------------------------------------------------------------------
// maint：MySQL（root，auth_socket；命令行 mysql，不经 shell）
// ---------------------------------------------------------------------------------------------------------
/**
 * mysql 命令行的开头：多机时本机没有 MySQL，按 /opt/jdy2/mysql-root.cnf（600，[client] host/user/password）连数据库机；
 * 单机没有这个文件，照旧 root + auth_socket。--defaults-extra-file 必须是第一个参数。
 *
 * @return list<string>
 */
function mysql_base_cmd(): array
{
    $cnf = '/opt/jdy2/mysql-root.cnf';
    if (is_file($cnf) && is_readable($cnf)) {
        return ['mysql', '--defaults-extra-file='.$cnf];
    }

    return ['mysql', '-uroot'];
}

/** @return array{0: int, 1: string, 2: string} [退出码, stdout, stderr] */
function mysql_run(string $sql): array
{
    $cmd = array_merge(mysql_base_cmd(), ['--batch', '--raw', '-N', '--default-character-set=utf8mb4']);
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($p)) {
        return [127, '', 'proc_open failed'];
    }
    fwrite($pipes[0], $sql);
    fclose($pipes[0]);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($p), $out, $err];
}

/** @return list<list<string>> */
function mysql_rows(string $sql): array
{
    [$rc, $out, $err] = mysql_run($sql);
    if ($rc !== 0) {
        throw new RuntimeException('mysql: '.scrub(trim($err), 200));
    }
    $rows = [];
    foreach (explode("\n", rtrim($out, "\n")) as $line) {
        if ($line !== '') {
            $rows[] = explode("\t", $line);
        }
    }

    return $rows;
}

function q(string $s): string
{
    return "'".str_replace(["\\", "'"], ["\\\\", "\\'"], $s)."'";
}

function ident(string $s): string
{
    if (! preg_match('/^[A-Za-z0-9_]{1,64}$/', $s)) {
        throw new RuntimeException('bad identifier');
    }

    return '`'.$s.'`';
}

const PARTITIONED = ['login_logs', 'audit_logs', 'event_index'];

/** 月分区：p_old + pYYYYMM… + pmax，保证覆盖到当月 + N 个月（同 log-service App\Log\Partitions，DDL 由 root 做） */
function maint_partitions(): array
{
    $ahead = conf_int('JDY2_LOG_PARTITION_MONTHS_AHEAD', 3, 1, 24);
    $first = new DateTimeImmutable(gmdate('Y-m-01'), new DateTimeZone('UTC'));
    $wanted = [];
    for ($i = 0; $i <= $ahead; $i++) {
        $wanted[] = $first->modify("+{$i} month");
    }
    $res = [];
    foreach (PARTITIONED as $t) {
        $exists = mysql_rows('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='.q(LOG_DB).' AND TABLE_NAME='.q($t));
        if (($exists[0][0] ?? '0') === '0') {
            $res[$t] = 'missing';

            continue;
        }
        $names = array_map(static fn ($r) => $r[0], mysql_rows('SELECT PARTITION_NAME FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA='.q(LOG_DB).' AND TABLE_NAME='.q($t).' AND PARTITION_NAME IS NOT NULL ORDER BY PARTITION_ORDINAL_POSITION'));
        $part = static fn (DateTimeImmutable $m): string => 'PARTITION p'.$m->format('Ym')." VALUES LESS THAN (TO_DAYS('".$m->modify('+1 month')->format('Y-m-d')."'))";
        if ($names === []) {
            $parts = ["PARTITION p_old VALUES LESS THAN (TO_DAYS('".$first->format('Y-m-d')."'))"];
            foreach ($wanted as $m) {
                $parts[] = $part($m);
            }
            $parts[] = 'PARTITION pmax VALUES LESS THAN MAXVALUE';
            [$rc, , $err] = mysql_run('ALTER TABLE '.ident(LOG_DB).'.'.ident($t).' PARTITION BY RANGE (TO_DAYS(`at`)) ('.implode(', ', $parts).');');
            $res[$t] = $rc === 0 ? 'partitioned' : 'error: '.scrub(trim($err), 160);

            continue;
        }
        $last = null;
        foreach ($names as $n) {
            if (preg_match('/^p(\d{6})$/', $n, $mm) && ($last === null || $mm[1] > $last)) {
                $last = $mm[1];
            }
        }
        $missing = array_values(array_filter($wanted, static fn ($m) => $last === null || $m->format('Ym') > $last));
        if ($missing === []) {
            $res[$t] = 'ok';

            continue;
        }
        if (! in_array('pmax', $names, true)) {
            $res[$t] = 'no pmax';

            continue;
        }
        $parts = array_map($part, $missing);
        $parts[] = 'PARTITION pmax VALUES LESS THAN MAXVALUE';
        [$rc, , $err] = mysql_run('ALTER TABLE '.ident(LOG_DB).'.'.ident($t).' REORGANIZE PARTITION pmax INTO ('.implode(', ', $parts).');');
        $res[$t] = $rc === 0 ? 'added '.implode(',', array_map(static fn ($m) => 'p'.$m->format('Ym'), $missing)) : 'error: '.scrub(trim($err), 160);
    }

    return $res;
}

/**
 * 只读汇聚账号的授权：严格等于 sync-sources.json 白名单（多的收回、少的补上），逐表逐列 SELECT。
 *
 * @return array<string, int|string>
 */
function maint_grants(): array
{
    $spec = load_json(SPEC_FILE);
    if (! is_array($spec['sources'] ?? null)) {
        throw new RuntimeException('缺 '.SPEC_FILE.'（先跑 34-log-digest.sh 安装）');
    }
    $hosts = array_map(static fn ($r) => $r[0], mysql_rows('SELECT host FROM mysql.user WHERE user='.q(READER_USER)));
    $hosts = array_values(array_intersect($hosts, ['localhost', '127.0.0.1']));
    if ($hosts === []) {
        return ['status' => 'no reader account (31-log-service.sh 建号)'];
    }
    // 现有表 / 列
    $cols = [];
    foreach (mysql_rows("SELECT TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA LIKE 'jdy2\\_%'") as $r) {
        $cols[$r[0]][$r[1]][$r[2]] = true;
    }
    $deny = '/^jdy2_(log|hardsys|hs_.*|bridge|tmp_.*)$/';
    if (str_starts_with(LOG_DB, 'jdy2_tmp_x1')) {
        $deny = '/^jdy2_(log|hardsys|hs_.*|bridge)$/';   // 测试：临时库里的模拟源表允许
    }
    $want = [];   // db.table => [cols]
    $add = static function (string $db, string $table, array $columns) use (&$want, $cols, $deny): void {
        if (preg_match($deny, $db) || ! isset($cols[$db][$table])) {
            return;
        }
        foreach ($columns as $c) {
            if (is_string($c) && isset($cols[$db][$table][$c])) {
                $want[$db.'.'.$table][$c] = true;
            }
        }
    };
    foreach ($spec['sources'] as $s) {
        if (! is_array($s) || ! is_array($s['columns'] ?? null)) {
            continue;
        }
        $targets = [];
        if (isset($s['db'])) {
            $db = (str_starts_with(LOG_DB, 'jdy2_tmp_x1') ? LOG_DB.'_src_' : DB_PREFIX).$s['db'];
            $targets[] = [$db, (string) $s['table']];
        } elseif (is_string($s['db_re'] ?? null) && is_string($s['table_re'] ?? null)) {
            $re = '/^[a-z0-9_]*(\(\[0-9\]\+\)[a-z0-9_]*)?$/';
            if (! preg_match($re, $s['db_re']) || ! preg_match($re, $s['table_re'])) {
                continue;
            }
            $prefix = str_starts_with(LOG_DB, 'jdy2_tmp_x1') ? LOG_DB.'_src_' : DB_PREFIX;
            foreach ($cols as $db => $tables) {
                if (! str_starts_with($db, $prefix) || ! preg_match('/^'.$s['db_re'].'$/', substr($db, strlen($prefix)))) {
                    continue;
                }
                foreach (array_keys($tables) as $t) {
                    if (preg_match('/^'.$s['table_re'].'$/', $t)) {
                        $targets[] = [$db, $t];
                    }
                }
            }
        }
        foreach ($targets as [$db, $t]) {
            $add($db, $t, $s['columns']);
            if (is_array($s['lookup'] ?? null) && is_string($s['lookup']['table'] ?? null)) {
                $add($db, $s['lookup']['table'], (array) ($s['lookup']['columns'] ?? []));
            }
        }
    }
    // 表级权限一律不该有：先单独收回（REVOKE ALL ON 表 会连同这张表的列权限一起收掉，所以要在读「现有列授权」之前做）。
    // 按 information_schema 里实际的 grantee 逐个收（对没有这条授权的 host 执行 REVOKE 会报 1147）
    $revoked = 0;
    $tsql = [];
    foreach (mysql_rows('SELECT DISTINCT GRANTEE, TABLE_SCHEMA, TABLE_NAME FROM information_schema.TABLE_PRIVILEGES WHERE GRANTEE LIKE '.q("'".READER_USER."'@%")) as $r) {
        if (! preg_match("/^'[A-Za-z0-9_]+'@'[A-Za-z0-9_.%:-]+'$/", $r[0])) {
            continue;
        }
        $tsql[] = 'REVOKE ALL PRIVILEGES ON '.ident($r[1]).'.'.ident($r[2]).' FROM '.$r[0].';';
        $revoked++;
    }
    if ($tsql !== []) {
        [$rc, , $err] = mysql_run(implode("\n", $tsql));
        if ($rc !== 0) {
            throw new RuntimeException('revoke 失败：'.scrub(trim($err), 200));
        }
    }
    // 逐个 host 对齐列授权：少的 GRANT，多的 REVOKE
    $sql = [];
    $granted = 0;
    foreach ($hosts as $h) {
        $grantee = q(READER_USER).'@'.q($h);
        $have = [];
        foreach (mysql_rows('SELECT TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMN_PRIVILEGES WHERE GRANTEE = '.q("'".READER_USER."'@'".$h."'")." AND PRIVILEGE_TYPE='SELECT'") as $r) {
            $have[$r[0].'.'.$r[1]][$r[2]] = true;
        }
        foreach ($want as $dt => $cs) {
            [$db, $t] = explode('.', $dt, 2);
            $missing = array_diff(array_keys($cs), array_keys($have[$dt] ?? []));
            if ($missing !== []) {
                $sql[] = 'GRANT SELECT ('.implode(', ', array_map('ident', $missing)).') ON '.ident($db).'.'.ident($t).' TO '.$grantee.';';
                $granted += count($missing);
            }
        }
        foreach ($have as $dt => $cs) {
            [$db, $t] = explode('.', $dt, 2);
            $extra = array_diff(array_keys($cs), array_keys($want[$dt] ?? []));
            if ($extra !== []) {
                $sql[] = 'REVOKE SELECT ('.implode(', ', array_map('ident', $extra)).') ON '.ident($db).'.'.ident($t).' FROM '.$grantee.';';
                $revoked += count($extra);
            }
        }
    }
    $wide = mysql_rows('SELECT COUNT(*) FROM information_schema.SCHEMA_PRIVILEGES WHERE GRANTEE LIKE '.q("'".READER_USER."'@%"))[0][0] ?? '0';
    $global = mysql_rows('SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE GRANTEE LIKE '.q("'".READER_USER."'@%")." AND PRIVILEGE_TYPE <> 'USAGE'")[0][0] ?? '0';
    if ($sql !== []) {
        [$rc, , $err] = mysql_run(implode("\n", $sql));
        if ($rc !== 0) {
            throw new RuntimeException('grant 失败：'.scrub(trim($err), 200));
        }
    }

    return ['tables' => count($want), 'granted_columns' => $granted, 'revoked' => $revoked, 'schema_privs' => (int) $wide, 'global_privs' => (int) $global];
}

/**
 * 过期分区归档：导出 jsonl.gz → 逐行校验 + 行数核对 + sha256 清单 → 再核一次行数 → DROP PARTITION。任何一步不对都不 DROP。
 *
 * @return list<array<string, mixed>>
 */
function maint_archive(): array
{
    $retain = [
        'login_logs' => conf_int('JDY2_LOG_RETAIN_LOGIN_MONTHS', 12, 6, 120),
        'audit_logs' => conf_int('JDY2_LOG_RETAIN_AUDIT_MONTHS', 12, 6, 120),
        'event_index' => conf_int('JDY2_LOG_RETAIN_EVENT_MONTHS', 6, 1, 120),
    ];
    $results = [];
    if (! ensure_dir(ARCHIVE_DIR, 0700)) {
        throw new RuntimeException('建不了归档目录');
    }
    foreach ($retain as $t => $months) {
        $cutoff = (new DateTimeImmutable(gmdate('Y-m-01'), new DateTimeZone('UTC')))->modify("-{$months} month")->format('Y-m-d');
        $parts = mysql_rows('SELECT PARTITION_NAME, FROM_DAYS(PARTITION_DESCRIPTION) FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA='.q(LOG_DB).' AND TABLE_NAME='.q($t)
            ." AND PARTITION_NAME IS NOT NULL AND PARTITION_DESCRIPTION <> 'MAXVALUE' ORDER BY PARTITION_ORDINAL_POSITION");
        foreach ($parts as [$p, $upper]) {
            if (! preg_match('/^p(_old|\d{6})$/', $p) || $upper > $cutoff) {
                continue;   // 上界晚于保留线：还在在线期
            }
            $results[] = archive_partition($t, $p, (string) $upper);
        }
    }

    return $results;
}

/** @return array<string, mixed> */
function archive_partition(string $t, string $p, string $upper): array
{
    $r = ['table' => $t, 'partition' => $p, 'upper' => $upper, 'ok' => false];
    $tbl = ident(LOG_DB).'.'.ident($t);
    $count = (int) (mysql_rows("SELECT COUNT(*) FROM {$tbl} PARTITION (".ident($p).')')[0][0] ?? -1);
    $r['rows'] = $count;
    $dir = ARCHIVE_DIR.'/'.$t;
    if (! ensure_dir($dir, 0700)) {
        $r['error'] = 'mkdir';

        return $r;
    }
    $base = $dir.'/'.$t.'.'.$p.'.'.gmdate('YmdHis');
    $gz = $base.'.jsonl.gz';
    if ($count > 0) {
        $free = @disk_free_space($dir);
        $est = (int) (mysql_rows('SELECT DATA_LENGTH FROM information_schema.PARTITIONS WHERE TABLE_SCHEMA='.q(LOG_DB).' AND TABLE_NAME='.q($t).' AND PARTITION_NAME='.q($p))[0][0] ?? 0);
        if ($free !== false && $free < max(1073741824, $est * 2)) {
            $r['error'] = 'disk_low';

            return $r;
        }
        $columns = array_map(static fn ($x) => $x[0], mysql_rows('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='.q(LOG_DB).' AND TABLE_NAME='.q($t).' ORDER BY ORDINAL_POSITION'));
        $obj = implode(', ', array_map(static fn ($c) => q($c).', '.ident($c), $columns));
        $sql = "SELECT JSON_OBJECT({$obj}) FROM {$tbl} PARTITION (".ident($p).') ORDER BY `id`';
        $proc = proc_open(array_merge(mysql_base_cmd(), ['--batch', '--raw', '-N', '--quick', '--default-character-set=utf8mb4', '-e', $sql]), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $out = $proc !== false ? gzopen($gz, 'wb6') : false;
        if (! is_resource($proc) || $out === false) {
            $r['error'] = 'export_open';
            @unlink($gz);

            return $r;
        }
        $n = 0;
        while (($line = fgets($pipes[1])) !== false) {
            gzwrite($out, $line);
            $n++;
        }
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($proc);
        gzclose($out);
        if ($rc !== 0 || $n !== $count) {
            $r['error'] = $rc !== 0 ? 'export_failed: '.scrub(trim($err), 120) : "export_rows {$n}/{$count}";
            @unlink($gz);

            return $r;
        }
        // 重新读一遍：gzip 完整、每行都是 JSON 对象、行数一致
        $in = gzopen($gz, 'rb');
        $m = 0;
        $minAt = null;
        $maxAt = null;
        $maxId = 0;
        while ($in !== false && ($line = gzgets($in)) !== false) {
            $j = json_decode($line, true);
            if (! is_array($j) || ! isset($j['id'], $j['at'])) {
                $m = -1;
                break;
            }
            $m++;
            $minAt = $minAt === null || $j['at'] < $minAt ? $j['at'] : $minAt;
            $maxAt = $maxAt === null || $j['at'] > $maxAt ? $j['at'] : $maxAt;
            $maxId = max($maxId, (int) $j['id']);
        }
        if ($in !== false) {
            gzclose($in);
        }
        if ($m !== $count) {
            $r['error'] = 'verify_failed';
            @unlink($gz);

            return $r;
        }
        $r += ['min_at' => $minAt, 'max_at' => $maxAt, 'max_id' => $maxId];
        $r['sha256'] = hash_file('sha256', $gz);
        $r['file'] = substr($gz, strlen(ARCHIVE_DIR) + 1);
        @chmod($gz, 0400);
    }
    $manifest = $r + ['db' => LOG_DB, 'exported_at' => gmdate('c'), 'format' => 'jsonl.gz, one JSON_OBJECT per row, ORDER BY id; times are UTC'];
    if (! write_atomic($base.'.manifest.json', (string) json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0400)) {
        $r['error'] = 'manifest';

        return $r;
    }
    if (isset($r['sha256']) && @file_put_contents(ARCHIVE_DIR.'/MANIFEST.sha256', $r['sha256'].'  '.$r['file']."\n", FILE_APPEND | LOCK_EX) === false) {
        $r['error'] = 'manifest_append';

        return $r;
    }
    // 再核一次行数（导出后又有迟到的数据写进这个老分区 → 这次不删，下次重导）
    $again = (int) (mysql_rows("SELECT COUNT(*) FROM {$tbl} PARTITION (".ident($p).')')[0][0] ?? -1);
    if ($again !== $count) {
        $r['error'] = "rows_changed {$count}->{$again}";

        return $r;
    }
    [$rc, , $err] = mysql_run("ALTER TABLE {$tbl} DROP PARTITION ".ident($p).';');
    if ($rc !== 0) {
        $r['error'] = 'drop_failed: '.scrub(trim($err), 120);

        return $r;
    }
    $r['ok'] = true;
    $r['dropped'] = true;

    return $r;
}

/** 非分区表按时间清理（运行账号没有 DELETE；root 分批删） @return array<string, int> */
function maint_retention(): array
{
    $days = [
        'sys_digest' => ['at', conf_int('JDY2_LOG_RETAIN_DIGEST_DAYS', 90, 7, 3650)],
        'job_runs' => ['at', conf_int('JDY2_LOG_RETAIN_JOB_DAYS', 90, 7, 3650)],
        'health_checks' => ['at', conf_int('JDY2_LOG_RETAIN_HEALTH_DAYS', 30, 7, 3650)],
        // 幂等键：调用方最长重投窗口（客户端 7 天、网关 spool 14 天）之后就没用了
        'ingest_keys' => ['created_at', conf_int('JDY2_LOG_RETAIN_INGEST_KEY_DAYS', 45, 21, 3650)],
        'security_events' => ['at', conf_int('JDY2_LOG_RETAIN_SECURITY_DAYS', 730, 180, 3650)],
        'log_access_audit' => ['at', conf_int('JDY2_LOG_RETAIN_ACCESS_DAYS', 1095, 365, 3650)],
    ];
    $out = [];
    foreach ($days as $t => [$col, $d]) {
        $exists = mysql_rows('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='.q(LOG_DB).' AND TABLE_NAME='.q($t))[0][0] ?? '0';
        if ($exists === '0') {
            continue;
        }
        $cut = gmdate('Y-m-d H:i:s', time() - $d * 86400);
        $total = 0;
        for ($i = 0; $i < 400; $i++) {
            $rows = mysql_rows('DELETE FROM '.ident(LOG_DB).'.'.ident($t).' WHERE '.ident($col).' < '.q($cut).' LIMIT 5000; SELECT ROW_COUNT();');
            $n = (int) ($rows[0][0] ?? 0);
            $total += $n;
            if ($n < 5000) {
                break;
            }
        }
        $out[$t] = $total;
    }

    return $out;
}

function cmd_maint(string $what): int
{
    ensure_dir(STATE_DIR, 0700);
    $steps = $what === 'all' ? ['partitions', 'grants', 'archive', 'retention'] : [$what];
    $records = [];
    $rc = 0;
    $now = time();
    foreach ($steps as $step) {
        try {
            switch ($step) {
                case 'partitions':
                    $r = maint_partitions();
                    $bad = array_filter($r, static fn ($v) => str_starts_with((string) $v, 'error') || $v === 'missing' || $v === 'no pmax');
                    say('partitions：'.json_encode($r, JSON_UNESCAPED_UNICODE));
                    $records[] = ['kind' => 'health', 'source_id' => 'm:partitions:'.$now, 'at' => $now, 'target' => 'maint:partitions', 'check_kind' => 'other', 'ok' => $bad === [], 'detail' => json_encode($r)];
                    $rc = $bad === [] ? $rc : 1;
                    break;
                case 'grants':
                    $r = maint_grants();
                    say('grants：'.json_encode($r, JSON_UNESCAPED_UNICODE));
                    $ok = ! isset($r['status']) && ($r['schema_privs'] ?? 1) === 0 && ($r['global_privs'] ?? 1) === 0;
                    $records[] = ['kind' => 'health', 'source_id' => 'm:grants:'.$now, 'at' => $now, 'target' => 'maint:reader-grants', 'check_kind' => 'other', 'ok' => $ok, 'value' => (int) ($r['tables'] ?? 0), 'detail' => json_encode($r, JSON_UNESCAPED_UNICODE)];
                    break;
                case 'archive':
                    foreach (maint_archive() as $a) {
                        say('archive：'.json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                        $records[] = ['kind' => 'health', 'source_id' => 'm:archive:'.$a['table'].':'.$a['partition'].':'.$now, 'at' => $now,
                            'target' => 'archive:'.$a['table'].':'.$a['partition'], 'check_kind' => 'archive', 'ok' => (bool) $a['ok'], 'value' => (int) ($a['rows'] ?? 0),
                            'detail' => $a['ok'] ? ('archived '.($a['file'] ?? '(empty)').' sha256='.substr((string) ($a['sha256'] ?? '-'), 0, 16)) : ('NOT dropped: '.($a['error'] ?? '?'))];
                        if (! $a['ok']) {
                            $rc = 1;
                        }
                    }
                    break;
                case 'retention':
                    $r = maint_retention();
                    say('retention：'.json_encode($r));
                    $records[] = ['kind' => 'health', 'source_id' => 'm:retention:'.$now, 'at' => $now, 'target' => 'maint:retention', 'check_kind' => 'other', 'ok' => true, 'value' => array_sum($r), 'detail' => json_encode($r)];
                    break;
                default:
                    warn("未知 maint 步骤：{$step}");

                    return 2;
            }
        } catch (Throwable $e) {
            warn("{$step} 失败：".scrub($e->getMessage(), 200));
            $records[] = ['kind' => 'health', 'source_id' => 'm:'.$step.':'.$now, 'at' => $now, 'target' => 'maint:'.$step, 'check_kind' => $step === 'archive' ? 'archive' : 'other', 'ok' => false, 'detail' => scrub($e->getMessage(), 300)];
            $rc = 1;
        }
    }
    queue_records($records);
    flush_pending();

    return $rc;
}

function cmd_selftest(): int
{
    $rc = 0;
    $tok = conf()['JDY2_LOG_TOKEN_LOG_DIGEST'] ?? '';
    say('口令 JDY2_LOG_TOKEN_LOG_DIGEST：'.($tok !== '' ? 'SET' : 'MISSING'));
    if ($tok === '') {
        $rc = 1;
    }
    [$status, $body] = post_ingest('{"records":[]}');
    $code = is_array($j = json_decode($body, true)) ? (string) ($j['code'] ?? '') : '';
    say("写入口（专属口令、空批次，应为 422 LOG_BATCH_INVALID）：{$status} {$code}");
    if ($status !== 422) {
        $rc = 1;
    }
    foreach ([STATE_DIR => '0700', CW_DIR_ROOT => '0700', CW_DIR_NGINX => '1770', TAIL_DIR => '0750'] as $d => $mode) {
        $st = @stat($d);
        $have = $st ? sprintf('%04o', $st['mode'] & 07777) : 'missing';
        say("目录 {$d}：{$have}（应为 {$mode}）".(is_link($d) ? ' 是符号链接！' : ''));
        if ($have !== $mode || is_link($d)) {
            $rc = 1;
        }
    }
    say('摘要文件 '.count(digest_files()).' 个；快照白名单 '.count(tail_files()).' 个；pending '.count(glob(STATE_DIR.'/pending/*.json') ?: []).' 批');

    return $rc;
}

// ---------------------------------------------------------------------------------------------------------
if (PHP_SAPI !== 'cli') {
    exit(1);
}
if (ROOT === '' && function_exists('posix_geteuid') && posix_geteuid() !== 0) {
    fwrite(STDERR, "要 root\n");
    exit(2);
}
$mode = $argv[1] ?? '';
try {
    exit(match ($mode) {
        'digest' => cmd_digest(),
        'tail' => cmd_tail(),
        'maint' => cmd_maint(in_array($argv[2] ?? 'all', ['partitions', 'grants', 'archive', 'retention', 'all'], true) ? ($argv[2] ?? 'all') : 'invalid'),
        'flush' => (static function (): int {
            flush_pending();

            return 0;
        })(),
        'selftest' => cmd_selftest(),
        default => (static function (): int {
            fwrite(STDERR, "用法：log-digest.php digest|tail|maint [partitions|grants|archive|retention|all]|flush|selftest\n");

            return 2;
        })(),
    });
} catch (Throwable $e) {
    fwrite(STDERR, 'log-digest 出错：'.get_class($e).': '.scrub($e->getMessage(), 300)."\n");
    exit(1);
}
