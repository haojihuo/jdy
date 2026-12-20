<?php

namespace App\Log;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * 日志哈希链（平台后台第三波 Y5 / 契约 product/24 F6；设计 07 §2.5）。
 *
 * 链 = 一张只追加的表 log_chain（运行账号只有 SELECT / INSERT，和正文表一样）：每写进一条「被链住的」正文行，同一个事务里追加一节
 *   hash = sha256(prev_hash + "\n" + canonical(行))     第一节的 prev_hash = 64 个 0
 * canonical(行) = JSON [表名, {列名升序: 字符串值或 null}]，**从库里读回来再算**（不同驱动的类型、精度以库里存的为准），
 * 不参与的列只有会被后续处理改动的（security_events.handled_by / handled_at）。
 * 被链住的表：audit_logs、login_logs、security_events（config logcenter.chain.tables）。量最大的 event_index / 系统运行类不链。
 *
 * 并发：MySQL 上用命名锁 GET_LOCK('jdy2_log_chain')（不需要任何表权限；运行账号没有 UPDATE，不能 SELECT … FOR UPDATE）
 * 把「读链尾 → 追加」串行化；锁在事务提交之后才放（withLock 包住整个写事务）。prev_hash 上还有唯一索引兜底：万一并发出叉，后写的整批回滚重投。
 *
 * 校验（verify）：按 seq 走链，查 ① 每节的 prev_hash = 上一节的 hash（断链）② 重算正文行的 hash（被改）③ 正文行不见了
 * （早于保留期的算 pruned，否则算 missing = 被删）④ 链开始之后写进被链表、却不在链上的行（unchained = 绕过写入口直接插库）
 * ⑤ 每日锚点文件（库外，见 anchor）里的 last_hash 与链上同一节一致、锚点文件之间的 prev_sha256 连续。
 */
final class LogChain
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public const LOCK = 'jdy2_log_chain';

    /** 正文里会被后续处理改写的列：不进 hash */
    private const MUTABLE = ['security_events' => ['handled_by', 'handled_at']];

    public static function enabled(): bool
    {
        return (bool) config('logcenter.chain.enabled', true);
    }

    /** @return list<string> */
    public static function tables(): array
    {
        $t = (array) config('logcenter.chain.tables', ['audit_logs', 'login_logs', 'security_events']);

        return array_values(array_intersect($t, ['audit_logs', 'login_logs', 'security_events', 'event_index']));
    }

    public static function chained(string $table): bool
    {
        return self::enabled() && in_array($table, self::tables(), true);
    }

    /**
     * 串行化写链：MySQL 拿命名锁，跑完（含事务提交）再放。其他驱动（测试用 sqlite）事务本身就是串行的，直接跑。
     *
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function withLock(callable $fn): mixed
    {
        if (! self::enabled() || DB::connection()->getDriverName() !== 'mysql') {
            return $fn();
        }
        $got = DB::selectOne('SELECT GET_LOCK(?, ?) AS l', [self::LOCK, (int) config('logcenter.chain.lock_wait', 10)]);
        if ((int) ($got->l ?? 0) !== 1) {
            throw new LogException('LOG_CHAIN_BUSY', '日志链忙，请稍后重投', 503);
        }
        try {
            return $fn();
        } finally {
            try {
                DB::select('SELECT RELEASE_LOCK(?)', [self::LOCK]);
            } catch (Throwable) {
                // 连接断了锁自动释放
            }
        }
    }

    /**
     * 在当前事务里给刚写进去的正文行追加链节（调用方已持 withLock）。
     *
     * @param  list<array{0: string, 1: int}>  $refs  [表名, 行 id]，按写入顺序
     */
    public static function append(array $refs): void
    {
        if ($refs === [] || ! self::enabled()) {
            return;
        }
        $tail = DB::table('log_chain')->orderByDesc('seq')->first(['hash']);
        $prev = $tail !== null ? (string) $tail->hash : self::GENESIS;
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s');
        foreach ($refs as [$table, $id]) {
            if (! self::chained($table)) {
                continue;
            }
            $row = DB::table($table)->where('id', $id)->first();
            if ($row === null) {
                throw new RuntimeException('log_chain: row vanished before chaining');
            }
            $hash = self::hash($prev, $table, (array) $row);
            DB::table('log_chain')->insert([
                'tbl' => $table,
                'row_id' => $id,
                'row_at' => (string) $row->at,
                'prev_hash' => $prev,
                'hash' => $hash,
                'created_at' => $now,
            ]);
            $prev = $hash;
        }
    }

    /** @param array<string, mixed> $row */
    public static function canonical(string $table, array $row): string
    {
        $skip = self::MUTABLE[$table] ?? [];
        $cols = [];
        foreach ($row as $k => $v) {
            if (in_array($k, $skip, true)) {
                continue;
            }
            $cols[(string) $k] = $v === null ? null : (is_bool($v) ? ($v ? '1' : '0') : (string) $v);
        }
        ksort($cols, SORT_STRING);

        return (string) json_encode([$table, $cols], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @param array<string, mixed> $row */
    public static function hash(string $prev, string $table, array $row): string
    {
        return hash('sha256', $prev."\n".self::canonical($table, $row));
    }

    /** @return array{seq: int, hash: string, row_at: ?string, created_at: ?string, entries: int}|null */
    public static function head(): ?array
    {
        $h = DB::table('log_chain')->orderByDesc('seq')->first(['seq', 'hash', 'row_at', 'created_at']);
        if ($h === null) {
            return null;
        }

        return ['seq' => (int) $h->seq, 'hash' => (string) $h->hash, 'row_at' => $h->row_at, 'created_at' => $h->created_at,
            'entries' => (int) DB::table('log_chain')->count()];
    }

    // ------------------------------------------------------------------ 校验

    /**
     * @return array{ok: bool, mode: string, from_seq: int, to_seq: int, checked: int, broken_links: int, mismatches: int, missing: int,
     *               pruned: int, unchained: int, anchors_checked: int, anchor_mismatches: int, first_problem_seq: ?int, problems: list<array<string, mixed>>}
     */
    public static function verify(bool $full = true, ?int $fromSeq = null, ?string $anchorDir = null): array
    {
        $r = ['ok' => true, 'mode' => $full ? 'full' : 'incremental', 'from_seq' => 0, 'to_seq' => 0, 'checked' => 0, 'broken_links' => 0,
            'mismatches' => 0, 'missing' => 0, 'pruned' => 0, 'unchained' => 0, 'anchors_checked' => 0, 'anchor_mismatches' => 0,
            'first_problem_seq' => null, 'problems' => []];
        $start = $full ? 0 : max(0, (int) $fromSeq);
        $prev = self::GENESIS;
        if ($start > 0) {
            $before = DB::table('log_chain')->where('seq', '<', $start)->orderByDesc('seq')->first(['hash']);
            $prev = $before !== null ? (string) $before->hash : self::GENESIS;
        }
        $prunedBefore = CarbonImmutable::now('UTC')->subDays(max(1, (int) config('logcenter.chain.prune_ok_after_days', 330)))->format('Y-m-d H:i:s');
        $first = true;
        $cursor = $start - 1;
        while (true) {
            $batch = DB::table('log_chain')->where('seq', '>', $cursor)->orderBy('seq')->limit(1000)->get();
            if ($batch->isEmpty()) {
                break;
            }
            $byTable = [];
            foreach ($batch as $e) {
                $byTable[(string) $e->tbl][] = (int) $e->row_id;
            }
            $rows = [];
            foreach ($byTable as $t => $ids) {
                if (! in_array($t, ['audit_logs', 'login_logs', 'security_events', 'event_index'], true)) {
                    continue;
                }
                foreach (DB::table($t)->whereIn('id', $ids)->get() as $row) {
                    $rows[$t][(int) $row->id] = (array) $row;
                }
            }
            foreach ($batch as $e) {
                $seq = (int) $e->seq;
                if ($first) {
                    $r['from_seq'] = $seq;
                    $first = false;
                }
                $r['to_seq'] = $seq;
                $r['checked']++;
                if (! hash_equals($prev, (string) $e->prev_hash)) {
                    $r['broken_links']++;
                    self::problem($r, $seq, 'broken_link');
                }
                $row = $rows[(string) $e->tbl][(int) $e->row_id] ?? null;
                if ($row === null) {
                    if ($e->row_at !== null && (string) $e->row_at < $prunedBefore) {
                        $r['pruned']++;
                    } else {
                        $r['missing']++;
                        self::problem($r, $seq, 'row_missing', (string) $e->tbl, (int) $e->row_id);
                    }
                } elseif (! hash_equals((string) $e->hash, self::hash((string) $e->prev_hash, (string) $e->tbl, $row))) {
                    $r['mismatches']++;
                    self::problem($r, $seq, 'row_changed', (string) $e->tbl, (int) $e->row_id);
                }
                $prev = (string) $e->hash;
                $cursor = $seq;
            }
        }
        if ($full) {
            $r['unchained'] = self::unchained();
            if ($r['unchained'] > 0) {
                self::problem($r, null, 'unchained_rows');
            }
        }
        $dir = $anchorDir ?? self::anchorDir();
        [$checked, $bad] = self::verifyAnchors($dir, $r);
        $r['anchors_checked'] = $checked;
        $r['anchor_mismatches'] = $bad;
        $r['ok'] = $r['broken_links'] === 0 && $r['mismatches'] === 0 && $r['missing'] === 0 && $r['unchained'] === 0 && $bad === 0;

        return $r;
    }

    /** 链开始之后写进被链表、却不在链上的行数 */
    public static function unchained(): int
    {
        $start = DB::table('log_chain')->orderBy('seq')->value('created_at');
        if ($start === null) {
            return 0;
        }
        $n = 0;
        foreach (self::tables() as $t) {
            $n += (int) DB::table($t)
                ->leftJoin('log_chain as c', function ($j) use ($t) {
                    $j->on('c.row_id', '=', $t.'.id')->where('c.tbl', '=', $t);
                })
                ->whereNull('c.seq')->where($t.'.created_at', '>', (string) $start)->count();
        }

        return $n;
    }

    /**
     * @param  array<string, mixed>  $r
     * @return array{0: int, 1: int}
     */
    private static function verifyAnchors(string $dir, array &$r): array
    {
        $checked = 0;
        $bad = 0;
        $prevSha = null;
        foreach (self::anchorFiles($dir) as $f) {
            $raw = @file_get_contents($f);
            $a = is_string($raw) ? json_decode($raw, true) : null;
            $checked++;
            if (! is_array($a) || ! isset($a['last_seq'], $a['last_hash'], $a['day'])) {
                $bad++;
                self::problem($r, null, 'anchor_unreadable', null, null, basename($f));
                $prevSha = is_string($raw) ? hash('sha256', $raw) : null;

                continue;
            }
            if ($prevSha !== null && ($a['prev_sha256'] ?? null) !== $prevSha) {
                $bad++;
                self::problem($r, null, 'anchor_sequence_broken', null, null, basename($f));
            }
            $prevSha = hash('sha256', (string) $raw);
            $seq = (int) $a['last_seq'];
            if ($seq <= 0) {
                continue;   // 链还没开始那天的锚点
            }
            $h = DB::table('log_chain')->where('seq', $seq)->value('hash');
            if ($h === null || ! hash_equals((string) $h, (string) $a['last_hash'])) {
                $bad++;
                self::problem($r, $seq, 'anchor_mismatch', null, null, basename($f));
            }
        }

        return [$checked, $bad];
    }

    /** @param array<string, mixed> $r */
    private static function problem(array &$r, ?int $seq, string $what, ?string $tbl = null, ?int $rowId = null, ?string $file = null): void
    {
        if ($seq !== null && $r['first_problem_seq'] === null) {
            $r['first_problem_seq'] = $seq;
        }
        if (count($r['problems']) < 20) {
            $r['problems'][] = array_filter(['seq' => $seq, 'what' => $what, 'tbl' => $tbl, 'row_id' => $rowId, 'file' => $file], static fn ($v) => $v !== null);
        }
    }

    // ------------------------------------------------------------------ 锚点与归档（库外文件）

    public static function anchorDir(): string
    {
        return rtrim((string) config('logcenter.chain.anchor_dir', '/opt/jdy2/log-chain/anchors'), '/');
    }

    public static function archiveDir(): string
    {
        return rtrim((string) config('logcenter.chain.archive_dir', '/opt/jdy2/log-chain/archive'), '/');
    }

    /** @return list<string> 按日期升序 */
    public static function anchorFiles(string $dir): array
    {
        $files = glob($dir.'/[0-9][0-9][0-9][0-9]/anchor-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9].json') ?: [];
        $files = array_values(array_filter($files, static fn ($f) => is_file($f) && ! is_link($f)));
        usort($files, static fn ($a, $b) => strcmp(basename($a), basename($b)));

        return $files;
    }

    /**
     * 给某一天（UTC）写锚点 + 归档。幂等：文件已在且内容一致 → unchanged；已在但对不上（链或锚点被改过）→ conflict（不覆盖）。
     * 只写新文件（先写临时文件再 link，已存在就失败），不改已有文件。
     *
     * @return array{day: string, anchor: string, archive: string, last_seq: int, entries_day: int}
     */
    public static function anchorDay(CarbonImmutable $day, ?string $anchorDir = null, ?string $archiveDir = null): array
    {
        $anchorDir ??= self::anchorDir();
        $archiveDir ??= self::archiveDir();
        $d = $day->setTimezone('UTC')->startOfDay();
        $from = $d->format('Y-m-d H:i:s');
        $to = $d->addDay()->format('Y-m-d H:i:s');
        $ymd = $d->format('Y-m-d');
        if ($d->addDay()->greaterThan(CarbonImmutable::now('UTC'))) {
            throw new RuntimeException('day_not_finished');
        }
        $last = DB::table('log_chain')->where('created_at', '<', $to)->orderByDesc('seq')->first(['seq', 'hash']);
        $dayQ = DB::table('log_chain')->where('created_at', '>=', $from)->where('created_at', '<', $to);
        $entries = (int) (clone $dayQ)->count();
        $firstDay = (clone $dayQ)->min('seq');

        // 归档：这一天的链节（只有 seq / 表 / 行 id / 时间 / 哈希，不含正文，无个人信息）。正文分区按保留期删掉后仍能证明链完整
        $archive = self::writeOnce($archiveDir.'/'.$d->format('Y').'/chain-'.$ymd.'.ndjson.gz', function () use ($from, $to): string {
            $lines = '';
            DB::table('log_chain')->where('created_at', '>=', $from)->where('created_at', '<', $to)->orderBy('seq')
                ->chunk(2000, function ($rows) use (&$lines): void {
                    foreach ($rows as $e) {
                        $lines .= json_encode(['seq' => (int) $e->seq, 'tbl' => $e->tbl, 'row_id' => (int) $e->row_id, 'row_at' => $e->row_at,
                            'prev_hash' => $e->prev_hash, 'hash' => $e->hash, 'created_at' => $e->created_at], JSON_UNESCAPED_SLASHES)."\n";
                    }
                });

            return (string) gzencode($lines, 6);
        }, compare: false);

        $prevFile = null;
        foreach (self::anchorFiles($anchorDir) as $f) {
            if (strcmp(basename($f), 'anchor-'.$ymd.'.json') < 0) {
                $prevFile = $f;
            }
        }
        $body = [
            'v' => 1,
            'day' => $ymd,
            'tz' => 'UTC',
            'last_seq' => $last !== null ? (int) $last->seq : 0,
            'last_hash' => $last !== null ? (string) $last->hash : self::GENESIS,
            'entries_day' => $entries,
            'first_seq_day' => $firstDay !== null ? (int) $firstDay : null,
            'archive' => 'chain-'.$ymd.'.ndjson.gz',
            'prev_anchor' => $prevFile !== null ? basename($prevFile) : null,
            'prev_sha256' => $prevFile !== null ? hash('sha256', (string) file_get_contents($prevFile)) : null,
        ];
        $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
        $anchor = self::writeOnce($anchorDir.'/'.$d->format('Y').'/anchor-'.$ymd.'.json', fn (): string => $json, compare: true);
        if ($anchor === 'written') {
            @file_put_contents($anchorDir.'/anchors.log', json_encode($body + ['sha256' => hash('sha256', $json)], JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
        }

        return ['day' => $ymd, 'anchor' => $anchor, 'archive' => $archive, 'last_seq' => $body['last_seq'], 'entries_day' => $entries];
    }

    /**
     * @param  callable(): string  $make
     * @return string written | unchanged | exists | conflict
     */
    private static function writeOnce(string $path, callable $make, bool $compare): string
    {
        $dir = dirname($path);
        if (is_link($dir) || is_link(dirname($dir))) {
            throw new RuntimeException('chain dir is a symlink');
        }
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException('cannot create '.$dir);
        }
        if (file_exists($path) || is_link($path)) {
            if (! $compare) {
                return 'exists';
            }

            return ! is_link($path) && (string) @file_get_contents($path) === $make() ? 'unchanged' : 'conflict';
        }
        $data = $make();
        $tmp = $dir.'/.tmp-'.bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $data) !== strlen($data)) {
            @unlink($tmp);
            throw new RuntimeException('cannot write '.$path);
        }
        @chmod($tmp, 0440);
        // link() 在目标已存在时失败：并发两个进程也不会互相覆盖
        $ok = @link($tmp, $path);
        @unlink($tmp);
        if (! $ok) {
            return $compare && (string) @file_get_contents($path) === $data ? 'unchanged' : 'conflict';
        }

        return 'written';
    }
}
