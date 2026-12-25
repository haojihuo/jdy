<?php

namespace App\Release;

use App\Services\Tenant\TenantDataPlane;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use RuntimeException;

/**
 * 数据流结果表：这家企业库里每一张 df_rt_ 开头的表导成一个表格（没有登记的也带上，用表名当名字）；客户导入数据流的原表格照原样放。
 * 数据流每跑一次会清空重写，所以一张表在同一个时间点的快照里读完，不会读到一半新一半旧。
 */
class ExportTables
{
    private const TABLE = '/^df_rt_[A-Za-z0-9_]+$/';

    /** 程序自己用的列 */
    private const SKIP = ['id', 'df_row', 'df_created_at'];

    protected int $maxRows = 100000;

    public function __construct(private readonly TenantDataPlane $plane) {}

    public function run(Job $job): void
    {
        $db = $this->db($job);
        $dirs = array_column($job->shared('systems'), 'dir', 'id');
        $job->each('tables', fn (): array => [...$this->units($job, $db, $dirs), ['files' => 1]], fn (array $u, Unit $out) => isset($u['files']) ? $this->files($job, $dirs, $out) : $this->table($job, $db, $u, $out));
    }

    public function estimate(Job $job): int
    {
        $n = 0;
        foreach ($this->db($job)->getSchemaBuilder()->getTables() as $t) {
            $n += preg_match(self::TABLE, $t['name']) === 1 ? (int) ($t['size'] ?? 0) : 0;
        }

        return $n * 2;
    }

    /** 必须是这家企业自己的库，不能落到各家共用的库上 */
    private function db(Job $job): Connection
    {
        $this->plane->configureForCompany($job->company);
        $db = $this->plane->db($job->company);
        if ($db->getName() === DB::getDefaultConnection()) {
            throw new RuntimeException('export: not tenant db');
        }

        return $db;
    }

    /** @param array<int, string> $dirs @return list<array<string, mixed>> */
    private function units(Job $job, Connection $db, array $dirs): array
    {
        // 早先登记的没有写是哪家；表本身在这家的库里，就是这家的
        $known = DB::table('df_result_tables')->where(static fn ($w) => $w->where('company_id', $job->company)->orWhereNull('company_id'))->orderBy('id')->get(['id', 'app_id', 'dataset_name', 'table_name'])->keyBy('table_name');
        $current = $db->getDatabaseName();
        $names = [];
        foreach ($db->getSchemaBuilder()->getTables() as $t) {
            // 有的版本会把别的库也列出来
            if (preg_match(self::TABLE, $t['name']) === 1 && in_array($t['schema'] ?? null, [null, $current, 'main'], true)) {
                $names[] = $t['name'];
            }
        }
        sort($names);
        $used = $out = [];
        foreach ($names as $name) {
            $r = $known[$name] ?? null;
            $dir = $r === null ? '没有登记的' : ($dirs[(int) $r->app_id] ?? '系统已删除');
            $used[$dir] ??= [];
            $out[] = ['table' => $name, 'id' => $r === null ? 0 : (int) $r->id, 'label' => $r === null ? $name : (string) $r->dataset_name,
                'path' => '数据流结果表/'.$dir.'/'.Names::unique($used[$dir], Names::clean($r->dataset_name ?? $name, $name, 60))];
        }

        return $out;
    }

    /** @param array<string, mixed> $u */
    private function table(Job $job, Connection $db, array $u, Unit $out): void
    {
        $table = (string) $u['table'];
        if (preg_match(self::TABLE, $table) !== 1) {
            throw new RuntimeException('export: bad table');
        }
        $schema = $db->getSchemaBuilder();
        if (! $schema->hasTable($table)) {
            $out->missing((string) $u['path'].'.xlsx', (string) $u['label'], '数据流结果表', '导出途中被删掉了');

            return;
        }
        $have = array_column($schema->getColumns($table), 'name');
        $cols = [];
        foreach (DB::table('df_result_table_fields')->where('result_table_id', $u['id'])->orderBy('sort_no')->orderBy('id')->get(['field_code', 'field_name']) as $f) {
            in_array($f->field_code, $have, true) && $cols[$f->field_code] = (string) $f->field_name;
        }
        foreach ($have as $c) {
            // 登记里没有的列也带上，列名当名字
            in_array($c, self::SKIP, true) || $cols[$c] ??= $c;
        }
        $json = in_array('df_row', $have, true);
        $key = in_array('id', $have, true) ? 'id' : throw new RuntimeException('export: result table without id');
        $tz = (string) config('app.timezone');
        $at = in_array('df_created_at', $have, true);
        // 老的结果表整行存在 df_row 里，没有自己的列：先看一遍有哪些键
        $db->beginTransaction();
        try {
            $total = $db->table($table)->count();
            if ($json) {
                $this->each($job, $db, $table, $key, static function (object $r) use (&$cols): void {
                    $row = json_decode((string) $r->df_row, true);
                    foreach (is_array($row) ? array_keys($row) : [] as $k) {
                        if (! isset($cols[$k]) && ! in_array((string) $k, $cols, true)) {
                            $cols['row:'.$k] = (string) $k;
                        }
                    }
                }, ['df_row']);
            }
            $wb = null;
            $books = $n = 0;
            $this->each($job, $db, $table, $key, function (object $r) use (&$wb, &$books, &$n, $cols, $u, $out, $json, $at, $tz): void {
                if ($wb === null || $wb->rows(0) >= $this->maxRows) {
                    $wb?->close();
                    $books++;
                    $wb = $this->book($out, $u, $books, $cols, $at);
                }
                $row = $json ? json_decode((string) $r->df_row, true) : null;
                $line = [];
                foreach (array_keys($cols) as $c) {
                    $c = (string) $c;
                    $line[] = self::cell(str_starts_with($c, 'row:') ? ($row[substr($c, 4)] ?? null) : ($r->{$c} ?? null));
                }
                $wb->row(0, $at ? [...$line, Job::time($r->df_created_at, $tz)] : $line);
                $n++;
            });
            if ($n !== $total) {
                throw new RuntimeException('export: result table count mismatch');
            }
        } finally {
            $db->rollBack();   // 只读，没有要保存的
        }
        ($wb ?? $this->book($out, $u, 1, $cols, $at))->close();
        $out->add('tables', 1);
        $out->add('tablerows', $n);
        $out->counted('数据流结果表', substr((string) $u['path'], strlen('数据流结果表/')), $n);
    }

    /** @param list<string> $cols */
    private function each(Job $job, Connection $db, string $table, string $key, callable $do, array $cols = ['*']): void
    {
        $last = null;
        do {
            $rows = $db->table($table)->when($last !== null, static fn ($q) => $q->where($key, '>', $last))->orderBy($key)->limit(1000)->get($cols === ['*'] ? $cols : [$key, ...$cols]);
            foreach ($rows as $r) {
                $last = $r->{$key};
                $do($r);
            }
            if ($rows->isNotEmpty()) {
                $job->pace();
            }
        } while ($rows->count() === 1000);
    }

    /** @param array<string, mixed> $u @param array<string, string> $cols */
    private function book(Unit $out, array $u, int $n, array $cols, bool $at): Workbook
    {
        $wb = new Workbook($out->file($u['path'].($n > 1 ? '-'.$n : '').'.xlsx'));
        $wb->sheet('数据', [...array_values($cols), ...($at ? ['算出来的时间'] : [])]);

        return $wb;
    }

    /** 导入数据流的原表格：在文件服务里，由文件服务核对是不是这家的 @param array<int, string> $dirs */
    private function files(Job $job, array $dirs, Unit $out): void
    {
        $used = [];
        $tz = (string) config('app.timezone');
        foreach (DB::table('df_file_import_jobs')->where('company_id', $job->company)->where('created_at', '<=', $job->cutoffAt($tz))->orderBy('id')->get(['id', 'app_id', 'file_name', 'storage_disk', 'storage_path']) as $f) {
            $dir = $dirs[(int) $f->app_id] ?? '系统已删除';
            $used[$dir] ??= [];
            $path = '数据流结果表/导入的表格/'.$dir.'/'.Names::unique($used[$dir], Names::clean($f->file_name, '表格'.$f->id, 80));
            $out->add('importfiles', 1);
            if ($f->storage_disk === 'oss') {
                $out->attach($path, 'id', (int) $f->storage_path, (string) $f->file_name, '数据流导入的表格');

                continue;
            }
            // 早先的存在本服务自己的目录里
            $h = Names::safe((string) $f->storage_path) ? Storage::disk('local')->readStream((string) $f->storage_path) : null;
            if (! is_resource($h)) {
                $out->missing($path, (string) $f->file_name, '数据流导入的表格', '文件找不到了');

                continue;
            }
            Fs::pump($h, $out->file($path), $job->tick(...));
            fclose($h);
        }
    }

    private static function cell(mixed $v): string|int|float|bool|null
    {
        return is_array($v) ? (json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '') : $v;
    }
}
