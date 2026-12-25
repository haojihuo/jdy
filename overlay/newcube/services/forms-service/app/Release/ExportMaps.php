<?php

namespace App\Release;

use App\Infrastructure\Mongo\MongoBsonJson;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/**
 * 地图：平面图原图（每一版）、单据里画在图上的标注、正式版（公示用的那一份）。
 * 标注的坐标是 0～1 的比例，照平面图的宽高画成网页，打开就能看；坐标另写在表格里。
 * 只看表在不在，不依赖地图程序：地图还没上的地方，这一步什么都不做。
 */
class ExportMaps
{
    private const STATE = ['draft' => '草稿', 'published' => '已发布'];

    private const KIND = ['Point' => '点', 'LineString' => '线', 'Polygon' => '区域'];

    public function __construct(private readonly TenantConnectionManager $tenants, private readonly AppObjectNames $names) {}

    public function run(Job $job): void
    {
        $this->tenants->configureMysql($job->company);
        $db = DB::connection(TenantConnectionManager::MYSQL_CONNECTION);
        $has = static fn (string $t): bool => $db->getSchemaBuilder()->hasTable($t);
        $job->each('maps', static function () use ($db, $has): array {
            $out = $used = [];
            foreach ($has('jdy2_map_plans') ? $db->table('jdy2_map_plans')->orderBy('sort')->orderBy('id')->get(['id', 'name', 'floor']) : [] as $p) {
                $out[] = ['plan' => (string) $p->id, 'dir' => Names::unique($used, Names::clean(trim($p->name.' '.$p->floor), '平面图', 50))];
            }
            $dirs = array_column($out, 'dir', 'plan');
            foreach ($has('jdy2_map_snapshots') ? $db->table('jdy2_map_snapshots')->orderBy('id')->get(['id', 'plan_id', 'ver', 'title', 'seq']) : [] as $s) {
                $out[] = ['snapshot' => (int) $s->id, 'base' => isset($dirs[$s->plan_id]) ? $dirs[$s->plan_id].'-第'.(int) $s->ver.'版' : null, 'file' => Names::unique($used, Names::clean($s->title, '正式版', 50).'-第'.(int) $s->seq.'份')];
            }

            return $out;
        }, fn (array $u, Unit $out) => isset($u['plan']) ? $this->plan($job, $db, $u, $out) : $this->snapshot($job, $db, $u, $out));
    }

    /** @param array{plan: string, dir: string} $u */
    private function plan(Job $job, Connection $db, array $u, Unit $out): void
    {
        $p = $db->table('jdy2_map_plans')->where('id', $u['plan'])->first();
        $tz = (string) config('app.timezone');
        $who = $job->shared('people')['user'] ?? [];
        $wb = new Workbook($out->file('地图/平面图/'.$u['dir'].'.xlsx'));
        $wb->sheet('每一版', ['平面图', '楼层', '启用', '第几版', '状态', '正在用', '宽', '高', '说明', '谁传的', '什么时候传的', '什么时候发布的', '原图']);
        $size = [];
        foreach ($db->table('jdy2_map_plan_versions')->where('plan_id', $u['plan'])->orderBy('ver')->get() as $v) {
            $n = (int) $v->ver;
            $size[$n] = [max(1, (int) $v->width), max(1, (int) $v->height)];
            $file = '地图/平面图/'.$u['dir'].'-第'.$n.'版';
            $out->attach($file.'.*', 'id', (int) $v->file_id, $u['dir'].' 第 '.$n.' 版', '地图平面图');
            $wb->row(0, [$p?->name, $p?->floor, $p?->status === 'active', $n, self::STATE[$v->state] ?? $v->state, (int) $p?->current_ver === $n, (int) $v->width, (int) $v->height, $v->note, $who['u'.$v->created_by] ?? '', Job::time($v->created_at, $tz), Job::time($v->published_at, $tz), $file]);
        }
        $wb->sheet('标注', ['系统', '表单', '单据编号', '画在第几版', '什么图形', '坐标（左上角是 0,0，右下角是 1,1；先横后竖）', '说明']);
        $pages = [];
        $n = 0;
        $draw = function (int $ver, string $label, array $shapes) use (&$pages, $size, $u, $out): void {
            if (! isset($size[$ver])) {
                return;   // 这一版已经没有了，坐标仍在表格里
            }
            $pages[$ver] ??= $this->open($out->file('地图/看图/'.$u['dir'].'-第'.$ver.'版.html'), $u['dir'].' 第 '.$ver.' 版', $u['dir'].'-第'.$ver.'版', $size[$ver]);
            Fs::write($pages[$ver], self::draw($shapes, $size[$ver], '#1f6feb', $label));
        };
        $cols = array_column($job->shared('columns'), null, 'id');
        $sys = array_column($job->shared('systems'), 'dir', 'id');
        $seen = [];
        foreach ($db->getSchemaBuilder()->hasTable('jdy2_map_plan_uses') ? $db->table('jdy2_map_plan_uses')->where('plan_id', $u['plan'])->orderBy('id')->get() : [] as $use) {
            $c = $cols[(int) $use->column_id] ?? null;
            if ($c === null || ! isset($sys[(int) $use->system_id])) {
                continue;   // 系统或表单已经删了
            }
            foreach ($this->records($job, $db, (int) $use->system_id, (int) $use->column_id, (string) $use->field_code) as [$id, $no, $value]) {
                if (($value['base']['id'] ?? null) !== $u['plan'] || ! is_array($value['shapes'] ?? null)) {
                    continue;
                }
                $ver = (int) ($value['base']['ver'] ?? 0);
                $seen[$id.'|'.$use->field_code] = [$sys[(int) $use->system_id], (string) $c['name'], $no];
                foreach ($value['shapes'] as $s) {
                    $wb->row(1, [$sys[(int) $use->system_id], $c['name'], $no, $ver, self::KIND[$s['type'] ?? ''] ?? '', json_encode($s['coordinates'] ?? null), '']);
                    $n++;
                }
                $draw($ver, $c['name'].' '.$no, $value['shapes']);
            }
        }
        // 换新版时一个个确认过的位置
        foreach ($db->getSchemaBuilder()->hasTable('jdy2_map_plan_adjusts') ? $db->table('jdy2_map_plan_adjusts')->where('plan_id', $u['plan'])->orderBy('id')->get() : [] as $a) {
            $at = $seen[$a->instance_id.'|'.$a->field_code] ?? null;
            $shapes = json_decode((string) $a->shapes, true);
            if ($at === null || ! is_array($shapes)) {
                continue;
            }
            foreach ($shapes as $s) {
                $wb->row(1, [...$at, (int) $a->ver, self::KIND[$s['type'] ?? ''] ?? '', json_encode($s['coordinates'] ?? null), '换新版时确认的位置']);
            }
            $draw((int) $a->ver, $at[1].' '.$at[2], $shapes);
        }
        $wb->close();
        foreach ($pages as $h) {
            Fs::write($h, "</svg></body></html>");
            Fs::close($h);
        }
        $out->add('plans', 1);
        $out->add('marks', $n);
    }

    /** 一张表单里的单据：[Mongo 编号, 显示的编号, 地图字段的值] @return \Generator<int, array{string, string, array<string, mixed>}> */
    private function records(Job $job, Connection $db, int $system, int $column, string $field): \Generator
    {
        $mongo = new Manager($this->tenants->buildMongoDsn());
        $coll = $this->tenants->tenantMysqlDatabaseName($job->company).'.'.$this->names->mongoFormInstances($system);
        $filter = ['system_id' => $system, 'column_id' => $column, 'status' => ['$ne' => 'deleted'], '$nor' => [['created_at' => ['$gt' => new UTCDateTime($job->cutoff * 1000)]]]];
        $last = null;
        do {
            $rows = $mongo->executeQuery($coll, new Query($last === null ? $filter : $filter + ['_id' => ['$gt' => $last]], ['sort' => ['_id' => 1], 'limit' => $job->batch]))->toArray();
            $ids = array_map(static fn (object $r): string => (string) $r->_id, $rows);
            $no = $ids === [] ? [] : $db->table($this->names->formInstancesIndex($system))->whereIn('mongo_instance_id', $ids)->pluck('id', 'mongo_instance_id')->all();
            foreach ($rows as $r) {
                $last = $r->_id;
                $id = (string) $r->_id;
                $v = ((array) (MongoBsonJson::normalize((array) $r)['root_values'] ?? []))[$field] ?? null;
                if (is_array($v)) {
                    yield [$id, (string) ($no[$id] ?? 'M'.$id), $v];
                }
            }
            if ($rows !== []) {
                $job->pace();
            }
        } while (count($rows) === $job->batch);
    }

    /** @param array{snapshot: int, base: ?string, file: string} $u */
    private function snapshot(Job $job, Connection $db, array $u, Unit $out): void
    {
        $s = $db->table('jdy2_map_snapshots')->where('id', $u['snapshot'])->first();
        if ($s === null) {
            return;
        }
        $tz = (string) config('app.timezone');
        $d = json_decode((string) $s->data, true);
        $d = is_array($d) ? $d : [];
        Fs::putJson($out->file('地图/正式版/'.$u['file'].'.json'), $d);
        $e = self::esc(...);
        $size = [max(1, (int) ($d['plan']['width'] ?? 1000)), max(1, (int) ($d['plan']['height'] ?? 1000))];
        $h = Fs::open($out->file('地图/正式版/'.$u['file'].'.html'), 'wb');
        $title = (string) ($d['print_config']['title'] ?? '') ?: (string) $s->title;
        Fs::write($h, self::head($title).'<h1>'.$e($title).'</h1><p>编制：'.$e($s->prepared_by).'　批准：'.$e($s->approved_by).'　批准时间：'.$e(Job::time($s->approved_at, $tz)).'　复评截止：'.$e($s->review_due).'</p>');
        foreach (is_array($d['views'] ?? null) && $d['views'] !== [] ? $d['views'] : [['key' => '', 'label' => '']] as $view) {
            $rules = array_column(is_array($view['rules'] ?? null) ? $view['rules'] : [], null, 'value');
            Fs::write($h, '<h2>'.$e($view['label'] ?? '').'</h2><p>'.implode('　', array_map(static fn (array $r): string => '<span style="color:'.self::color($r['color'] ?? '').'">■</span> '.$e($r['label'] ?? $r['value'] ?? ''), array_values($rules))).'</p>'.self::svg($size, $u['base']));
            foreach (is_array($d['items'] ?? null) ? $d['items'] : [] as $i) {
                $level = $i['levels'][$view['key'] ?? ''] ?? '';
                Fs::write($h, self::draw((array) ($i['shapes'] ?? []), $size, self::color($rules[$level]['color'] ?? ''), trim(($i['name'] ?? '').' '.$level)));
            }
            Fs::write($h, '</svg>');
            $p = $d['print'][$view['key'] ?? ''] ?? [];
            if (is_array($p['table']['rows'] ?? null) && $p['table']['rows'] !== []) {
                Fs::write($h, '<h3>'.$e($d['print_config']['tableTitle'] ?? '清单').'</h3><table><tr><th>名称</th><th>等级</th>'.implode('', array_map(static fn (array $c): string => '<th>'.$e($c['label'] ?? '').'</th>', $p['table']['columns'] ?? [])).'</tr>');
                foreach ($p['table']['rows'] as $r) {
                    Fs::write($h, '<tr><td>'.$e($r['name'] ?? '').'</td><td>'.$e($r['level'] ?? '').'</td>'.implode('', array_map(static fn (mixed $c): string => '<td>'.$e($c).'</td>', $r['cells'] ?? [])).'</tr>');
                }
                Fs::write($h, '</table>');
            }
            if (is_array($p['compare']['rows'] ?? null) && $p['compare']['rows'] !== []) {
                Fs::write($h, '<h3>'.$e($d['print_config']['compareTitle'] ?? '对比').'</h3><table><tr><th>名称</th><th>分数</th><th>等级</th></tr>');
                foreach ($p['compare']['rows'] as $r) {
                    Fs::write($h, '<tr><td>'.$e($r['label'] ?? '').'</td><td>'.$e($r['score'] ?? '').'</td><td>'.$e($r['level'] ?? '').'</td></tr>');
                }
                Fs::write($h, '</table>');
            }
        }
        Fs::write($h, '</body></html>');
        Fs::close($h);
        $out->add('snapshots', 1);
    }

    /** @param array{int, int} $size @return resource */
    private function open(string $file, string $title, string $base, array $size)
    {
        $h = Fs::open($file, 'wb');
        Fs::write($h, self::head($title).'<h1>'.self::esc($title).'</h1><p>鼠标放在图形上，会显示是哪张单据。</p>'.self::svg($size, $base));

        return $h;
    }

    private static function head(string $title): string
    {
        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="script-src \'none\'"><title>'.self::esc($title).'</title>'
            .'<style>body{margin:24px;font:14px/1.7 sans-serif}svg{width:100%;max-width:1400px;height:auto;border:1px solid #ccc;background:#fafafa}table{border-collapse:collapse}td,th{border:1px solid #bbb;padding:4px 10px;text-align:left}</style></head><body>';
    }

    /** 底图是 jpg 还是 png，这一步还不知道：两个都写上，在的那个会显示 @param array{int, int} $size */
    private static function svg(array $size, ?string $base): string
    {
        $s = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$size[0].' '.$size[1].'">';
        foreach ($base === null ? [] : ['jpg', 'png'] as $x) {
            $s .= '<image href="../平面图/'.self::esc(rawurlencode($base).'.'.$x).'" width="'.$size[0].'" height="'.$size[1].'"/>';
        }

        return $s;
    }

    /** @param array<mixed> $shapes @param array{int, int} $size */
    private static function draw(array $shapes, array $size, string $color, string $label): string
    {
        $w = max(2, (int) round(max($size) / 500));
        $at = static fn (mixed $p): ?array => is_array($p) && is_numeric($p[0] ?? null) && is_numeric($p[1] ?? null) ? [round($p[0] * $size[0], 1), round($p[1] * $size[1], 1)] : null;
        $line = static fn (mixed $ps): string => implode(' ', array_map(static fn (array $p): string => $p[0].','.$p[1], array_filter(array_map($at, is_array($ps) ? array_values($ps) : []))));
        $s = '';
        foreach ($shapes as $g) {
            $c = $g['coordinates'] ?? null;
            $s .= match ($g['type'] ?? '') {
                'Point' => ($p = $at($c)) === null ? '' : '<circle cx="'.$p[0].'" cy="'.$p[1].'" r="'.($w * 3).'" fill="'.$color.'"/>',
                'LineString' => '<polyline points="'.$line($c).'" fill="none" stroke="'.$color.'" stroke-width="'.($w * 2).'"/>',
                'Polygon' => '<polygon points="'.$line($c[0] ?? []).'" fill="'.$color.'" fill-opacity=".35" stroke="'.$color.'" stroke-width="'.$w.'"/>',
                default => '',
            };
        }

        return '<g><title>'.self::esc($label).'</title>'.$s.'</g>';
    }

    private static function color(mixed $c): string
    {
        return is_string($c) && preg_match('/^#[0-9a-f]{3,8}$/i', $c) === 1 ? $c : '#999999';
    }

    private static function esc(mixed $v): string
    {
        return htmlspecialchars(is_scalar($v) ? (string) $v : '', ENT_QUOTES | ENT_SUBSTITUTE);
    }
}
