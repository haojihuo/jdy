<?php

namespace App\Release;

use App\Infrastructure\Mongo\MongoBsonJson;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use RuntimeException;

/**
 * 表单数据：每张表单一个 xlsx（子表各占一个工作表）、一个 ndjson 原始数据，附件记下引用，由文件服务那一步去核对。
 *
 * 和数据列表页一样以 Mongo 为准：按「系统 + 栏目」取，去掉已删除的；含草稿。不看导出人的数据权限（只有超级管理员能发起）。
 */
class ExportForms
{
    private const STATUS = ['submitted' => '已提交', 'draft' => '草稿', 'pending' => '审批中', 'approving' => '审批中', 'approved' => '已通过', 'rejected' => '已驳回', 'returned' => '已退回', 'revoked' => '已撤回', 'cancelled' => '已取消'];

    /** 主表多少行换一个文件 */
    protected int $maxRows = 100000;

    /** 一个子表最多多少行（Excel 一页最多 1048576） */
    protected int $maxLines = 900000;

    private Manager $mongo;

    private string $db;

    /** @var array{user: array<string, string>, iam: array<string, string>, dept: array<string, string>} */
    private array $people;

    public function __construct(
        private readonly TenantConnectionManager $tenants,
        private readonly AppObjectNames $names,
    ) {}

    public function run(Job $job): void
    {
        $this->connect($job);
        $this->people = $job->shared('people');
        $dirs = array_column($job->shared('systems'), 'dir', 'id');
        $job->each('forms', static fn (): array => array_values(array_map(
            static fn (array $c): array => $c + ['sysdir' => $dirs[$c['system']]],
            array_filter($job->shared('columns'), static fn (array $c): bool => in_array($c['type'], ['form', 'flow_form'], true)),
        )), fn (array $u, Unit $out) => $this->form($job, $u, $out));
    }

    public function estimate(Job $job): int
    {
        $this->connect($job);
        $bytes = 0;
        foreach ($this->mongo->executeCommand($this->db, new Command(['listCollections' => 1, 'nameOnly' => true])) as $c) {
            if (preg_match('/form_instance(s|_lines)$/', $c->name) === 1) {
                $s = $this->mongo->executeCommand($this->db, new Command(['collStats' => $c->name]))->toArray()[0];
                $bytes += (int) ($s->size ?? 0);
            }
        }

        // 压缩前大约是库里的两倍（xlsx 的中间文件 + 原始数据）
        return $bytes * 2;
    }

    private function connect(Job $job): void
    {
        $this->tenants->configureMysql($job->company);
        $this->db = $this->tenants->tenantMysqlDatabaseName($job->company);
        $this->mongo = new Manager($this->tenants->buildMongoDsn());
    }

    /** @param array<string, mixed> $u */
    private function form(Job $job, array $u, Unit $out): void
    {
        $coll = $this->db.'.'.$this->names->mongoFormInstances($u['system']);
        $filter = ['system_id' => $u['system'], 'column_id' => $u['id'], 'status' => ['$ne' => 'deleted'], '$nor' => [['created_at' => ['$gt' => new UTCDateTime($job->cutoff * 1000)]]]];
        $fields = new ExportFields($this->schemas($u, $coll, $filter));
        $path = $u['sysdir'].'/'.$u['dir'];
        $subIds = array_merge([], ...array_column(array_values($fields->subs), 'keys'));
        $lines = new ExportLines($this->mongo, $this->db.'.'.$this->names->mongoFormInstanceLines($u['system']), $subIds, $job, $job->path('work/forms/lines.tmp'));

        $before = $this->count($coll, $filter);
        $raw = Fs::open($out->file('原始数据/'.$path.'.ndjson'), 'wb');
        Fs::line($raw, ['说明' => '第一行是字段说明，从第二行起一行一条单据', '系统' => $u['name'] === '' ? null : $u['sysdir'], '表单' => $u['name'], '字段' => self::describe($fields)]);
        $wb = $sheets = null;
        $books = $n = 0;
        $last = null;
        do {
            $f = $last === null ? $filter : $filter + ['_id' => ['$gt' => $last]];
            $rows = $this->mongo->executeQuery($coll, new Query($f, ['sort' => ['_id' => 1], 'limit' => $job->batch]))->toArray();
            $docs = [];
            foreach ($rows as $r) {
                $last = $r->_id;
                $docs[(string) $r->_id] = MongoBsonJson::normalize((array) $r);
            }
            $index = $this->index($u['system'], array_keys($docs));
            $detail = $lines->of(array_keys($docs));
            foreach ($docs as $id => $d) {
                if ($wb === null || $wb->rows($sheets['main']) >= $this->maxRows || $this->full($wb, $sheets['subs'])) {
                    $wb?->close();
                    $books++;
                    [$wb, $sheets] = $this->book($out->file('表单数据/'.$path.($books > 1 ? '-'.$books : '').'.xlsx'), $fields);
                }
                $this->record($u, $out, $fields, $wb, $sheets, $raw, (string) $id, $d, $index[$id] ?? null, $detail[$id] ?? []);
                $n++;
            }
            if ($rows !== []) {
                $job->pace();
            }
        } while (count($rows) === $job->batch);
        if ($wb === null) {
            [$wb] = $this->book($out->file('表单数据/'.$path.'.xlsx'), $fields);
        }
        $wb->close();
        Fs::close($raw);
        $lines->close();

        // 途中可能有人删单据，所以是「不多于开始时、不少于结束时」；对不上就整张重做，几次都不行整包算失败
        $after = $this->count($coll, $filter);
        if ($n > $before || $n < $after) {
            throw new RuntimeException('export: form count mismatch');
        }
        $out->add('forms', 1);
        $out->add('records', $n);
        $out->counted('表单', $u['sysdir'].' / '.$u['name'], $n);
    }

    /**
     * @param  array<string, mixed>  $u
     * @param  array<string, mixed>  $d
     * @param  array<string, list<array<string, mixed>>>  $detail
     * @param  array{main: int, subs: array<string, int>}  $sheets
     * @param  resource  $raw
     */
    private function record(array $u, Unit $out, ExportFields $fields, Workbook $wb, array $sheets, $raw, string $id, array $d, ?int $no, array $detail): void
    {
        $no = $no === null ? 'M'.$id : (string) $no;
        $values = (array) ($d['root_values'] ?? []);
        $used = [];
        $attach = function (array $item) use (&$used, $u, $no, $out): string {
            $name = is_scalar($item['name'] ?? null) ? (string) $item['name'] : '';
            $file = '附件/'.$u['sysdir'].'/'.$u['dir'].'/'.$no.'/'.Names::unique($used, Names::clean($name, '附件', 80));
            $from = $u['sysdir'].' / '.$u['name'].' / '.$no;
            is_numeric($item['id'] ?? null) ? $out->attach($file, 'id', (int) $item['id'], $name, $from) : $out->attach($file, 'key', self::key((string) ($item['url'] ?? '')) ?? '', $name, $from);

            return $file;
        };

        // 附件换成包内路径。原始数据和表格用同一份，两边写的路径一样
        $values = self::files($values, $attach);
        $subs = [];
        foreach ($fields->subs as $k => $s) {
            $rows = [];
            foreach ($s['keys'] as $key) {
                array_push($rows, ...($detail[$key] ?? []));
                unset($detail[$key]);
            }
            foreach ($s['keys'] as $key) {
                $inline = $values[$key] ?? null;
                if ($rows === [] && is_array($inline) && array_is_list($inline)) {
                    $rows = array_values(array_filter($inline, 'is_array')); // 少数老单据的子表直接存在主表里
                }
                unset($values[$key]);
            }
            $subs[$k] = array_map(static fn (array $r): array => self::files($r, $attach), $rows);
        }

        $who = $this->people['user']['u'.($d['created_by'] ?? '')] ?? '';
        $status = (string) ($d['status'] ?? '');
        $created = Job::time($d['created_at'] ?? null);
        $line = [$no, self::STATUS[$status] ?? $status, $who, $created, Job::time($d['updated_at'] ?? null)];
        foreach ($fields->main as $f) {
            $line[] = $this->text($f, ExportFields::pick($values, $f['keys']));
        }
        $wb->row($sheets['main'], $line);
        foreach ($subs as $k => $rows) {
            foreach ($rows as $i => $r) {
                $line = [$no, $i + 1];
                foreach ($fields->subs[$k]['columns'] as $f) {
                    $line[] = $this->text($f, ExportFields::pick($r, $f['keys']));
                }
                $wb->row($sheets['subs'][$k], $line);
                $out->add('lines', 1);
            }
        }
        Fs::line($raw, ['单据编号' => $no, 'id' => $id, 'status' => $status, 'created_by' => $who, 'created_at' => $created, 'updated_at' => Job::time($d['updated_at'] ?? null), 'values' => (object) $values, 'subforms' => (object) $subs]
            + ($detail === [] ? [] : ['其他明细' => array_map(static fn (array $rows): array => array_map(static fn (array $r): array => self::files($r, $attach), $rows), $detail)]));
    }

    /** 认附件不看字段类型，看样子：有名字、有地址或文件号的一项。富文本里的图片也算 */
    private static function files(mixed $v, callable $attach): mixed
    {
        if (is_string($v)) {
            return ! str_contains($v, '/storage/') || ! str_contains($v, '<') ? $v : (string) preg_replace_callback('/(\ssrc\s*=\s*)(["\'])([^"\']*\/storage\/[^"\']+)\2/i',
                static fn (array $m): string => $m[1].$m[2].htmlspecialchars($attach(['name' => basename((string) parse_url(html_entity_decode($m[3]), PHP_URL_PATH)), 'url' => html_entity_decode($m[3])]), ENT_QUOTES).$m[2], $v);
        }
        if (! is_array($v)) {
            return $v;
        }
        if (isset($v['name']) && array_key_exists('url', $v) && (is_numeric($v['id'] ?? null) || self::key((string) (is_scalar($v['url']) ? $v['url'] : '')) !== null)) {
            return ['name' => $v['name'], 'size' => $v['size'] ?? null, 'type' => $v['type'] ?? null, 'file' => $attach($v)];
        }

        return array_map(static fn (mixed $x): mixed => self::files($x, $attach), $v);
    }

    /** 文件地址里的存储路径 */
    private static function key(string $url): ?string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $at = strpos($path, '/storage/');

        return $at === false ? null : rawurldecode(substr($path, $at + 9));
    }

    /** @param array{type: string, options: array<string, string>} $f */
    private function text(array $f, mixed $v): string|int|float|bool|null
    {
        if ($v === null || $v === '' || $v === []) {
            return null;
        }
        $type = $f['type'];
        if (str_starts_with($type, 'member') || str_starts_with($type, 'department')) {
            $map = str_starts_with($type, 'member') ? $this->people['iam'] : $this->people['dept'];
            $p = str_starts_with($type, 'member') ? 'i' : 'd';

            return implode('、', array_map(static fn (mixed $x): string => is_array($x) ? (string) ($x['name'] ?? $x['label'] ?? $map[$p.($x['id'] ?? '')] ?? '') : ($map[$p.$x] ?? (string) $x), is_array($v) && array_is_list($v) ? $v : [$v]));
        }
        if ($f['options'] !== []) {
            return implode('、', array_map(static fn (mixed $x): string => is_array($x) ? self::plain($x) : ($f['options']['='.$x] ?? (string) $x), is_array($v) && array_is_list($v) ? $v : [$v]));
        }
        if ($type === 'date_range' && is_array($v)) {
            return implode(' 至 ', array_map(self::plain(...), $v));
        }
        if ($type === 'rich_text' && is_string($v)) {
            $v = (string) preg_replace('/<img\b[^>]*\ssrc\s*=\s*["\']([^"\']*)["\'][^>]*>/i', '[图片：$1]', $v);

            return trim(html_entity_decode(strip_tags((string) preg_replace('/<(br|\/p|\/div|\/li|\/tr|\/h[1-6])\b[^>]*>/i', "\n", $v)), ENT_QUOTES | ENT_HTML5));
        }

        return is_array($v) ? self::plain($v) : $v;
    }

    /** 任何样子的值 → 给人看的文字 */
    private static function plain(mixed $v): string
    {
        if (is_bool($v)) {
            return $v ? '是' : '否';
        }
        if (! is_array($v)) {
            return $v === null ? '' : (string) $v;
        }
        if (isset($v['file']) && is_string($v['file'])) {
            return $v['file'];
        }
        if (array_is_list($v)) {
            return implode(isset($v[0]['file']) ? "\n" : '、', array_filter(array_map(self::plain(...), $v), static fn (string $s): bool => $s !== ''));
        }
        foreach (['label', 'name', 'title', 'address', 'text'] as $k) {
            if (is_scalar($v[$k] ?? null) && (string) $v[$k] !== '') {
                return (string) $v[$k];
            }
        }
        if (is_array($v['displaySnapshot'] ?? null)) {
            return implode(' ', array_filter(array_map(self::plain(...), array_values($v['displaySnapshot'])), static fn (string $s): bool => $s !== ''));
        }

        return json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) ?: '';
    }

    /** @return array{Workbook, array{main: int, subs: array<string, int>}} */
    private function book(string $file, ExportFields $fields): array
    {
        $wb = new Workbook($file);
        $main = $wb->sheet('数据', ['单据编号', '状态', '提交人', '提交时间', '更新时间', ...array_column(array_values($fields->main), 'label')]);
        $subs = [];
        foreach ($fields->subs as $k => $s) {
            $subs[$k] = $wb->sheet($s['label'], ['单据编号', '行号', ...array_column(array_values($s['columns']), 'label')]);
        }

        return [$wb, ['main' => $main, 'subs' => $subs]];
    }

    /** @param array<string, int> $subs */
    private function full(Workbook $wb, array $subs): bool
    {
        foreach ($subs as $s) {
            if ($wb->rows($s) >= $this->maxLines) {
                return true;
            }
        }

        return false;
    }

    /**
     * 最新一版在前，后面是还有单据在用的老版本。
     *
     * @param  array<string, mixed>  $u
     * @param  array<string, mixed>  $filter
     * @return list<array<int, mixed>>
     */
    private function schemas(array $u, string $coll, array $filter): array
    {
        $defs = DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table($this->names->formDefinitions($u['system']))
            ->where('system_id', $u['system'])->where('column_id', $u['id'])->orderByRaw("case when status = 'published' then 0 else 1 end")->orderByDesc('version')->orderByDesc('id')->get(['id', 'mongo_object_id']);
        [$db, $name] = explode('.', $coll, 2);
        $inUse = $this->mongo->executeCommand($db, new Command(['distinct' => $name, 'key' => 'definition_id', 'query' => $filter]))->toArray()[0]->values;
        $inUse = array_flip(array_map('intval', array_filter($inUse, 'is_numeric')));
        $out = [];
        foreach ($defs as $i => $d) {
            if (($i > 0 && ! isset($inUse[(int) $d->id])) || preg_match('/^[0-9a-f]{24}$/i', (string) $d->mongo_object_id) !== 1) {
                continue;
            }
            $r = $this->mongo->executeQuery($this->db.'.'.$this->names->mongoFormSchemas($u['system']), new Query(['_id' => new ObjectId((string) $d->mongo_object_id)], ['limit' => 1]))->toArray();
            $s = $r === [] ? [] : (array) (MongoBsonJson::normalize((array) $r[0])['schema'] ?? []);
            $out[] = array_values((array) ($s['fieldSchema'] ?? $s['fields'] ?? []));
        }

        return $out;
    }

    /** @param list<string> $ids @return array<string, int> 单据的 Mongo 编号 => 列表里显示的编号 */
    private function index(int $system, array $ids): array
    {
        return $ids === [] ? [] : DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table($this->names->formInstancesIndex($system))
            ->whereIn('mongo_instance_id', $ids)->pluck('id', 'mongo_instance_id')->map(static fn (mixed $v): int => (int) $v)->all();
    }

    /** @param array<string, mixed> $filter */
    private function count(string $coll, array $filter): int
    {
        [$db, $name] = explode('.', $coll, 2);

        return (int) $this->mongo->executeCommand($db, new Command(['count' => $name, 'query' => $filter]))->toArray()[0]->n;
    }

    /** @return array<string, mixed> 字段说明：只有名字和类型，不放别的设置 */
    private static function describe(ExportFields $f): array
    {
        $one = static fn (array $x): array => ['name' => $x['label'], 'keys' => $x['keys'], 'type' => $x['type']];

        return ['main' => array_map($one, array_values($f->main)), 'subforms' => array_map(static fn (array $s): array => ['name' => $s['label'], 'keys' => $s['keys'], 'columns' => array_map($one, array_values($s['columns']))], array_values($f->subs))];
    }
}
