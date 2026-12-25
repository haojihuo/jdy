<?php

namespace App\Release;

use App\Jdy2\CustomerStats\TenantProbe;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Secrets;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use RuntimeException;

/** 看板：每个系统一个 xlsx，写明每个看板有哪些图表、每个图表用到哪些数据。看板里的数字是从表单现算的，表单数据已经在包里。 */
class ExportBoards
{
    private const WIDGET = ['text' => '文字', 'clock' => '时钟', 'counter' => '数字', 'metric' => '指标卡', 'bar' => '柱状图', 'line' => '折线图', 'pie' => '饼图', 'ranking' => '排行榜', 'table' => '明细表', 'progress' => '进度图', 'filter' => '筛选'];

    private const SOURCE = ['form' => '表单', 'aggregation' => '聚合表', 'data_factory' => '数据流'];

    private const SUM = ['sum' => '求和', 'avg' => '平均', 'max' => '最大', 'min' => '最小', 'count' => '计数', 'distinct_count' => '去重计数', 'earliest' => '最早', 'latest' => '最晚'];

    private const CALC = ['ratio' => '占比', 'mom' => '环比', 'yoy' => '同比'];

    private const DATE = ['year' => '按年', 'year_quarter' => '按季度', 'year_month' => '按月', 'year_week' => '按周', 'year_month_day' => '按天'];

    private const OP = ['eq' => '等于', 'neq' => '不等于', 'in' => '等于任意一个', 'not_in' => '不等于任何一个', 'contains' => '包含', 'not_contains' => '不包含', 'gt' => '大于', 'gte' => '大于或等于', 'lt' => '小于', 'lte' => '小于或等于', 'between' => '在范围内',
        'is_empty' => '没有填', 'is_not_empty' => '填了', 'empty' => '没有填', 'not_empty' => '填了', 'today' => '是今天', 'yesterday' => '是昨天', 'this_week' => '是本周', 'this_month' => '是本月', 'this_quarter' => '是本季度', 'this_year' => '是今年', 'recent_days' => '是最近几天'];

    public function __construct(private readonly TenantProbe $probe) {}

    public function run(Job $job): void
    {
        $this->probe->forget();
        if (! $this->probe->exists($job->company)) {
            throw new RuntimeException('export: no tenant db');
        }
        $by = [];
        foreach ($job->shared('columns') as $c) {
            $by[$c['system']][$c['id']] = $c['name'];
        }
        $users = $job->shared('people')['user'];
        $job->each('boards', function () use ($job): array {
            $has = $this->probe->hasTable($job->company, 'dashboard_definitions') ? $this->probe->table($job->company, 'dashboard_definitions')->distinct()->pluck('system_app_id')->map(static fn (mixed $v): int => (int) $v)->all() : [];

            return array_values(array_filter($job->shared('systems'), static fn (array $s): bool => in_array($s['id'], $has, true)));
        }, fn (array $s, Unit $out) => $this->system($job, $s, $by[$s['id']] ?? [], $users, $out));
    }

    /** @param array{id: int, name: string, dir: string} $s @param array<int, string> $names @param array<string, string> $users */
    private function system(Job $job, array $s, array $names, array $users, Unit $out): void
    {
        $cid = $job->company;
        $tz = (string) config('app.timezone');
        $live = $this->probe->hasTable($cid, 'form_publish')
            ? $this->probe->table($cid, 'form_publish')->where('company_id', $cid)->where('system_app_id', $s['id'])->where('status', 1)->pluck('definition_id', 'column_id')->all() : [];
        $wb = new Workbook($out->file('看板/'.$s['dir'].'.xlsx'));
        $wb->sheet('看板', ['看板', '哪一版', '第几次保存', '有几个图表', '算谁的数据', '自动刷新', '谁保存的', '什么时候保存的']);
        $wb->sheet('图表', ['看板', '哪一版', '第几个', '图表名称', '类型', '数据来自', '按什么分', '算什么', '筛选条件', '文字内容']);
        $n = $boards = 0;
        // 每保存一次存一行，只要最新的一版和正在用的一版
        foreach ($this->probe->table($cid, 'dashboard_definitions')->where('system_app_id', $s['id'])->where('created_at', '<=', $job->cutoffAt($tz))->groupBy('column_id')->orderBy('column_id')->selectRaw('column_id, max(id) as last_id')->get() as $c) {
            $job->tick();
            $name = $names[(int) $c->column_id] ?? null;
            if ($name === null) {
                continue; // 看板已经删了
            }
            $on = (int) ($live[$c->column_id] ?? 0);
            $boards++;
            foreach (array_unique([(int) $c->last_id, $on]) as $id) {
                $r = $id > 0 ? $this->probe->table($cid, 'dashboard_definitions')->where('id', $id)->where('system_app_id', $s['id'])->where('column_id', $c->column_id)->first() : null;
                if ($r === null) {
                    continue;
                }
                $d = json_decode((string) $r->schema_json, true);
                if (! is_array($d)) {
                    throw new RuntimeException('export: board not readable');
                }
                $d = Secrets::strip($d);
                $which = $id === $on ? ($id === (int) $c->last_id ? '正在用' : '正在用（后来又改过，还没发布）') : ($on > 0 ? '最新改的，还没发布' : '没有发布');
                $g = (array) ($d['globalSettings'] ?? []);
                $list = self::list($d['widgets'] ?? null);
                $wb->row(0, [$name, $which, (int) $r->version, count($list), ($g['dataScope'] ?? null) === 'viewer' ? '看的人能看到的数据' : '全部数据',
                    empty($g['autoRefresh']) ? '不刷新' : '每 '.(int) ($g['refreshInterval'] ?? 60).' 秒', (int) $r->created_by <= 0 ? '系统' : ($users['u'.(int) $r->created_by] ?? '（已不在企业的人）'), Job::time($r->created_at, $tz)]);
                foreach ($list as $i => $w) {
                    $b = (array) ($w['dataBinding'] ?? []);
                    $src = (array) ($w['dataSource'] ?? []);
                    $type = self::str($w, 'widgetType');
                    $wb->row(1, [$name, $which, $i + 1, self::str($w, 'title'), self::WIDGET[$type] ?? '其他', ($src === [] ? null : trim((self::SOURCE[self::str($src, 'sourceType')] ?? '').' '.self::str($src, 'sourceName'))),
                        self::lines(array_map(self::field(...), self::list($b['dimensions'] ?? null))),
                        self::lines([...array_map(self::metric(...), self::list($b['metrics'] ?? null)), ...array_map(static fn (array $m): string => '现在的值：'.self::metric($m), self::list($b['currentValueField'] ?? null)), ...array_map(static fn (array $m): string => '目标：'.self::metric($m), self::list($b['targetValueField'] ?? null))]),
                        self::filters($b, $this->fieldNames($b)), $type === 'text' ? trim(strip_tags(self::str($w, 'content'))) : null]);
                    $n++;
                }
            }
        }
        $wb->close();
        $out->add('boards', $boards);
        $out->add('widgets', $n);
        $out->counted('看板', $s['dir'], $boards);
    }

    /** 筛选条件里只存了字段编号，名字从同一个图表别的地方找 @param array<mixed> $b @return array<string, string> */
    private function fieldNames(array $b): array
    {
        $out = [];
        foreach (['dimensions', 'metrics', 'currentValueField', 'targetValueField'] as $k) {
            foreach (self::list($b[$k] ?? null) as $f) {
                $out['='.self::str($f, 'fieldId')] = self::str($f, 'fieldName');
            }
        }

        return $out;
    }

    /** @param array<mixed> $b @param array<string, string> $names */
    private static function filters(array $b, array $names): ?string
    {
        $out = [];
        foreach (self::list($b['filters'] ?? null) as $f) {
            $id = self::str($f, 'fieldId');
            $name = self::str($f, 'fieldName') ?: ($names['='.$id] ?? '');
            $v = (array) ($f['value'] ?? null);
            $flat = [];
            array_walk_recursive($v, static function (mixed $x) use (&$flat): void {
                is_scalar($x) && $flat[] = is_bool($x) ? ($x ? '是' : '否') : (string) $x;
            });
            $out[] = '「'.($name !== '' ? $name : '字段 '.$id).'」'.(self::OP[self::str($f, 'operator')] ?? '符合条件').($flat === [] ? '' : ' '.implode('、', $flat));
        }

        return $out === [] ? null : implode(($b['filterMatchMode'] ?? 'all') === 'any' ? "\n或者 " : "\n并且 ", $out);
    }

    /** @param array<mixed> $f */
    private static function field(array $f): string
    {
        $alias = self::str($f, 'alias');
        $name = self::str($f, 'fieldName');

        return $name.($alias !== '' && $alias !== $name ? '（显示成「'.$alias.'」）' : '').(isset(self::DATE[self::str($f, 'dateGranularity')]) ? '，'.self::DATE[self::str($f, 'dateGranularity')] : '');
    }

    /** @param array<mixed> $f */
    private static function metric(array $f): string
    {
        $calc = self::str($f, 'calculation') ?: self::str($f, 'advancedCalculation');

        return self::field($f).'，'.(self::SUM[self::str($f, 'aggregation')] ?? '原值').(isset(self::CALC[$calc]) ? '，再算'.self::CALC[$calc] : '');
    }

    /** @param list<string> $a */
    private static function lines(array $a): ?string
    {
        return $a === [] ? null : implode("\n", $a);
    }

    private static function str(mixed $a, string $k): string
    {
        $v = is_array($a) ? ($a[$k] ?? null) : null;

        return is_scalar($v) ? trim((string) $v) : '';
    }

    /** @return list<array<mixed>> */
    private static function list(mixed $v): array
    {
        return is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
    }
}
