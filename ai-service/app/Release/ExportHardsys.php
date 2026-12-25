<?php

namespace App\Release;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Secrets;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use PDO;
use RuntimeException;

/**
 * AI 写程序做的系统（hardsys）：每个系统的业务数据（一张表一个 xlsx）、程序、原型、方案、调研报告、上传的资料。
 *
 * 放在 AI 服务里做：写系统的那个程序用自己的账号跑，写不进导出目录；这里用平台现有的数据库账号只读。
 * 是哪家的只看 hs_systems.company_id；库名、目录名都从系统的英文名算出来，不信别处存的。
 */
class ExportHardsys
{
    private const DB = 'jdy2_hardsys';

    private const ROOT = 'AI 写程序做的系统/';

    /** 框架自己的表和流水，没有业务内容 */
    private const SKIP = ['migrations', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'sessions', 'hs_idempotency_keys', 'hs_sequences', 'hs_audit_logs'];

    private const STATUS = ['deployed' => '正在用', 'prototyping' => '在做原型', 'developing' => '在写程序'];

    protected int $maxRows = 100000;

    public function run(Job $job): void
    {
        $job->each('hardsys', fn (): array => $this->list($job), function (array $u, Unit $out) use ($job): void {
            match ($u['do']) {
                'about' => $this->about($job, $u, $out),
                'table' => $this->table($job, $u, $out),
                default => $this->code($job, $u, $out),
            };
        });
    }

    public function estimate(Job $job): int
    {
        $n = 0;
        foreach ($this->systems($job) as $s) {
            $n += (int) (DB::selectOne('select sum(data_length) n from information_schema.tables where table_schema = ?', [self::base($s->slug)])->n ?? 0) * 2 + 30 * 1048576;
        }

        return $n;
    }

    /** @return list<object> */
    private function systems(Job $job): array
    {
        if (DB::selectOne('select 1 from information_schema.schemata where schema_name = ?', [self::DB]) === null) {
            if (is_dir($this->home())) {
                throw new RuntimeException('export: hardsys db not readable');   // 装了却读不到，不能当成没有
            }

            return [];
        }
        $out = $this->db(self::DB)->table('hs_systems')->where('company_id', $job->company)->orderBy('id')->get(['id', 'slug', 'name', 'description', 'status', 'created_at'])->all();
        foreach ($out as $s) {
            if (preg_match('/^[a-z][a-z0-9-]{1,19}$/', (string) $s->slug) !== 1) {
                throw new RuntimeException('export: bad slug');
            }
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function list(Job $job): array
    {
        $out = $used = [];
        foreach ($this->systems($job) as $s) {
            $dir = Names::unique($used, Names::clean($s->name, $s->slug, 40));
            $base = self::base($s->slug);
            $u = ['id' => (int) $s->id, 'slug' => $s->slug, 'name' => (string) $s->name, 'dir' => $dir];
            $out[] = ['do' => 'about'] + $u;
            $ran = $this->db(self::DB)->table('hs_deployments')->where('system_id', $s->id)->whereNotNull('db_name')->exists();
            $there = DB::selectOne('select 1 from information_schema.schemata where schema_name = ?', [$base]) !== null;
            if ($ran && ! $there) {
                throw new RuntimeException('export: hardsys data not readable');
            }
            $names = [];
            foreach ($there ? DB::select("select table_name t from information_schema.tables where table_schema = ? and table_type = 'BASE TABLE' order by table_name", [$base]) : [] as $t) {
                if (! in_array($t->t, self::SKIP, true)) {
                    $out[] = ['do' => 'table', 'table' => $t->t, 'file' => Names::unique($names, Names::clean($t->t, '表', 60))] + $u;
                }
            }
            $out[] = ['do' => 'code'] + $u;
        }

        return $out;
    }

    /** @param array<string, mixed> $u */
    private function about(Job $job, array $u, Unit $out): void
    {
        $db = $this->db(self::DB);
        $s = $db->table('hs_systems')->where('company_id', $job->company)->where('id', $u['id'])->first() ?? throw new RuntimeException('export: system gone');
        $dir = self::ROOT.$u['dir'];
        $tz = 'UTC';
        $h = Fs::open($out->file($dir.'/说明.txt'), 'wb');
        Fs::write($h, "\xEF\xBB\xBF".$s->name."\r\n".$s->description."\r\n\r\n状态：".(self::STATUS[$s->status] ?? $s->status)."\r\n\r\n"
            ."数据：每张表一个 xlsx，时间是系统里存的原样。\r\n程序：全部源代码。要自己运行，需要技术人员装 PHP 8.3 和 MySQL，执行 composer install 和 npm install；登录、人员和部门原来由平台提供，要自己接。\r\n原型：打开「原型」里的 index.html 看样子，有的浏览器要放到网站上才能打开。\r\n");
        Fs::close($h);
        $plan = $db->table('hs_plans')->where('system_id', $u['id'])->orderByRaw("case when status = 'approved' then 0 else 1 end")->orderByDesc('version')->first(['version', 'markdown']);
        $plan !== null && self::put($out->file($dir.'/方案.md'), (string) $plan->markdown);
        $r = $db->table('hs_research_reports as r')->join('hs_pm_sessions as p', 'p.id', '=', 'r.session_id')->where('p.system_id', $u['id'])->where('p.company_id', $job->company)->orderByDesc('r.id')->first(['r.markdown']);
        $r !== null && self::put($out->file($dir.'/调研报告.md'), (string) $r->markdown);
        $used = [];
        foreach ($db->table('hs_uploads')->where('system_id', $u['id'])->orderBy('id')->get(['id', 'filename', 'text']) as $f) {
            // 平台只存了里面的文字，没有存原文件
            self::put($out->file($dir.'/上传的资料/'.Names::unique($used, Names::clean($f->filename, '资料'.$f->id, 80).'.txt')), "\xEF\xBB\xBF".$f->text);
        }
        $out->add('hardsystems', 1);
    }

    /** @param array<string, mixed> $u */
    private function table(Job $job, array $u, Unit $out): void
    {
        $base = self::base($u['slug']);
        $db = $this->db($base);
        $path = self::ROOT.$u['dir'].'/数据/'.$u['file'];
        $cols = [];
        foreach (DB::select('select column_name c, column_comment m from information_schema.columns where table_schema = ? and table_name = ? order by ordinal_position', [$base, $u['table']]) as $c) {
            // 像口令的列不带
            if (Secrets::strip([$c->c => 1]) !== []) {
                $cols[$c->c] = (string) $c->m !== '' ? $c->m : $c->c;
            }
        }
        if ($cols === []) {
            $out->missing($path.'.xlsx', $u['table'], 'AI 写程序做的系统 / '.$u['name'], '导出途中被删掉了');

            return;
        }
        $q = static fn (string $n): string => '`'.str_replace('`', '``', $n).'`';
        $db->beginTransaction();   // 数和取在同一个时间点
        try {
            $total = (int) $db->table($u['table'])->count();
            $db->getPdo()->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);   // 一行一行地取，不全装进内存
            $wb = null;
            $books = $n = 0;
            foreach ($db->cursor('select '.implode(',', array_map($q, array_keys($cols))).' from '.$q($u['table'])) as $r) {
                if ($wb === null || $wb->rows(0) >= $this->maxRows) {
                    $wb?->close();
                    $books++;
                    $wb = new Workbook($out->file($path.($books > 1 ? '-'.$books : '').'.xlsx'));
                    $wb->sheet('数据', array_values($cols));
                }
                $wb->row(0, array_map(static fn (mixed $v): mixed => is_string($v) && ! mb_check_encoding($v, 'UTF-8') ? '（不是文字）' : $v, array_values((array) $r)));
                if (++$n % 1000 === 0) {
                    $job->tick();
                }
            }
            if ($n !== $total) {
                throw new RuntimeException('export: hardsys count mismatch');
            }
        } finally {
            $db->disconnect();
        }
        if ($wb === null) {
            $wb = new Workbook($out->file($path.'.xlsx'));
            $wb->sheet('数据', array_values($cols));
        }
        $wb->close();
        $out->add('hardrows', $n);
        $out->counted('AI 写的系统', $u['name'].' / '.$u['table'], $n);
    }

    /** 程序和原型 @param array<string, mixed> $u */
    private function code(Job $job, array $u, Unit $out): void
    {
        $home = $this->home();
        $dir = $home.'/'.$u['slug'];
        if (is_link($dir) || ! is_dir($dir)) {
            if ($this->db(self::DB)->table('hs_deployments')->where('system_id', $u['id'])->exists() || $this->db(self::DB)->table('hs_prototypes')->where('system_id', $u['id'])->whereNotNull('dist_path')->exists()) {
                $out->missing(self::ROOT.$u['dir'].'/程序', $u['name'], 'AI 写程序做的系统', '程序文件不在这台服务器上');
            }

            return;
        }
        $this->tree($job, $out, $dir, '', self::ROOT.$u['dir'].'/程序/', $u['name'], ['proto' => 1]);
        // 原型：正在用的那一版，网页和源代码
        $now = realpath($dir.'/proto/current');
        if ($now !== false && preg_match('#^'.preg_quote((string) realpath($dir), '#').'/proto/v\d+/dist$#', $now) === 1) {
            $this->tree($job, $out, $now, '', self::ROOT.$u['dir'].'/原型/', $u['name']);
            is_dir(dirname($now).'/web') && $this->tree($job, $out, dirname($now).'/web', '', self::ROOT.$u['dir'].'/原型源代码/', $u['name']);
        }
    }

    /** @param array<string, int> $not 最上一层跳过的 */
    private function tree(Job $job, Unit $out, string $dir, string $rel, string $to, string $name, array $not = []): void
    {
        foreach (scandir($dir.'/'.$rel) ?: [] as $f) {
            $p = $dir.'/'.$rel.$f;
            $r = $rel.$f;
            if ($f === '.' || $f === '..' || isset($not[$f]) || is_link($p) || in_array($f, ['vendor', 'node_modules', '.git'], true) || in_array($r, ['bootstrap/cache', 'storage/framework', 'storage/logs'], true)
                || preg_match('/^\.env|\.(env|key|pem|p12|pfx|log)$|^auth\.json$/i', $f) === 1) {
                continue;   // 第三方组件能重新装；口令和日志不带
            }
            if (is_dir($p)) {
                $this->tree($job, $out, $dir, $r.'/', $to, $name);

                continue;
            }
            $job->tick();
            if (! Names::safe($to.$r) || ! is_file($p) || ! is_readable($p)) {
                $out->missing(Names::safe($to.$r) ? $to.$r : rtrim($to, '/'), $f, 'AI 写程序做的系统 / '.$name, '这个文件读不出来');

                continue;
            }
            $in = Fs::open($p, 'rb');
            Fs::pump($in, $out->file($to.$r), $job->tick(...));
            fclose($in);
            $out->add('hardfiles', 1);
        }
    }

    protected function home(): string
    {
        return dirname(base_path()).'/hardsys/workspaces';
    }

    private static function base(string $slug): string
    {
        return 'jdy2_hs_'.str_replace('-', '_', $slug);
    }

    private function db(string $name): Connection
    {
        if ($name !== self::DB && preg_match('/^jdy2_hs_[a-z0-9_]{2,20}$/', $name) !== 1) {
            throw new RuntimeException('export: bad db');
        }
        config(['database.connections.release_'.$name => ['database' => $name] + (array) config('database.connections.'.DB::getDefaultConnection())]);

        return DB::connection('release_'.$name);
    }

    private static function put(string $file, string $s): void
    {
        $h = Fs::open($file, 'wb');
        Fs::write($h, $s);
        Fs::close($h);
    }
}
