<?php

namespace App\Survey\Io;

use App\Models\Survey;
use App\Models\SurveyResponse;
use App\Survey\AnswerFormatter;
use App\Survey\AnswerShape;
use App\Survey\ExamScorer;
use App\Survey\PrivacyDigest;
use App\Survey\QuestionType as T;
use App\Survey\StatsBuilder;
use App\Survey\VersionBook;
use Illuminate\Database\Eloquent\Builder;

/**
 * 答卷 → xlsx：答卷、统计汇总、题目对照三张表。
 * 每份答卷按提交时那一版的题目翻译；现在的题在前，改过题型的旧答案单独成列，删掉的题排在最后。
 */
final class ResponseExporter
{
    public const MAX_RESPONSES = 5000;

    public const MAX_COLUMNS = 3000;

    public const MAX_CELLS = 1_500_000;

    public function __construct(private readonly StatsBuilder $stats) {}

    /**
     * @param  Builder<SurveyResponse>  $query  已经限定在这份问卷里、筛选好的
     * @param  array{format: string, single: bool, stats: bool, links: bool, meta: bool, origin: string, range: string}  $opt
     * @return int 份数
     */
    public function write(string $path, Survey $survey, Builder $query, array $opt): int
    {
        $total = (clone $query)->count();
        if ($total > self::MAX_RESPONSES) {
            throw new IoException('SURVEY_EXPORT_TOO_MANY', "一次最多导出 ".self::MAX_RESPONSES." 份，现在有 {$total} 份。请按提交时间分几次导", 422, ['total' => $total, 'limit' => self::MAX_RESPONSES]);
        }
        $versions = (clone $query)->reorder()->distinct()->orderBy('version')->pluck('version')->map(fn ($v) => (int) $v)->all();
        $book = new VersionBook($survey, $versions);
        $blocks = $this->blocks($book, $versions);
        $expanded = $opt['format'] === 'expanded';

        $cols = [];
        foreach ($blocks as $b) {
            array_push($cols, ...$this->columns($b, $expanded, $opt['links']));
        }
        $current = $book->current();
        $isExam = ExamScorer::enabled($current) || array_filter($versions, fn ($v) => ExamScorer::enabled($book->schema($v))) !== [];
        $many = count($versions) > 1;
        $head = ['序号', '答卷编号', '提交时间', '填写用时（秒）', '填写人'];
        if ($opt['meta']) {
            array_push($head, 'IP', '设备标识');
        }
        if ($isExam) {
            array_push($head, '得分', '满分', '是否及格', '超时交卷');
        }
        if ($many) {
            $head[] = '题目版本';
        }
        $width = count($head) + count($cols);
        if ($width > self::MAX_COLUMNS || $width * max(1, $total) > self::MAX_CELLS) {
            throw new IoException('SURVEY_EXPORT_TOO_WIDE', $expanded
                ? '拆开以后列太多，请改用「方便看」，或按提交时间分几次导'
                : '内容太多，请按提交时间分几次导', 422, ['columns' => $width, 'total' => $total]);
        }

        $xlsx = new XlsxBook($path);
        $xlsx->sheet('答卷');
        $xlsx->row([...$head, ...array_column($cols, 'h')], XlsxBook::S_HEADER);
        $exp = now()->addDays(FileLink::DAYS)->getTimestamp();
        $link = $opt['links'] ? fn (string $fid) => FileLink::url($opt['origin'], $survey->company_id, $survey->id, $fid, $exp) : null;
        $totals = [];
        $n = 0;
        foreach ((clone $query)->reorder()->orderBy('id')->lazy(500) as $r) {
            /** @var SurveyResponse $r */
            $n++;
            $v = (int) $r->version;
            $named = $r->user_id !== null;
            $row = [$n, $r->id, XlsxBook::dateTime($r->submitted_at->format('Y-m-d H:i:s')), $r->duration_sec,
                $named ? ($r->user_name ?? "用户#{$r->user_id}") : '匿名'];
            if ($opt['meta']) {
                array_push($row, $named ? PrivacyDigest::visible($r->ip) : null, $named ? PrivacyDigest::visible($r->device_id) : null);
            }
            if ($isExam) {
                $totals[$v] ??= ExamScorer::totalScore($book->schema($v));
                $graded = $r->score !== null;
                array_push($row, $r->score, $graded ? $totals[$v] : null, $graded ? ($r->score >= $book->passScore($v) ? '及格' : '不及格') : null, $r->timed_out ? '是' : null);
            }
            if ($many) {
                $row[] = $v;
            }
            $answers = $r->answers ?? [];
            foreach ($cols as $c) {
                $row[] = $this->cell($c, $answers, $r, $book, $v, $link);
            }
            $xlsx->row($row);
        }
        if ($opt['stats']) {
            $this->statsSheet($xlsx, $this->stats->build($survey, clone $query, $book), $opt['range'], $n, $current);
        }
        if (! $opt['single']) {
            $this->questionSheet($xlsx, $blocks);
        }
        $xlsx->close();

        return $n;
    }

    /**
     * 要导出的题：现在的题（同题型的旧选项并进来）→ 改过题型的旧答案 → 已删除的题
     *
     * @param  list<int>  $versions
     * @return list<array{q: array<string, mixed>, no: string, state: string, versions: list<int>, gone: array<string, true>}>
     */
    private function blocks(VersionBook $book, array $versions): array
    {
        $current = array_values(array_filter($book->current()['questions'] ?? [], fn ($q) => T::isAnswerable($q['type'])));
        $no = QuestionSheet::numbers($book->current()['questions'] ?? []);
        $cur = $old = $gone = [];
        foreach ($current as $q) {
            $cur[$q['id']] = ['q' => $q, 'no' => $no[$q['id']], 'state' => '现在的题', 'versions' => [], 'gone' => []];
        }
        foreach ($versions as $v) {
            $vno = QuestionSheet::numbers($book->schema($v)['questions'] ?? []);
            foreach ($book->schema($v)['questions'] ?? [] as $q) {
                if (! T::isAnswerable($q['type'])) {
                    continue;
                }
                $id = $q['id'];
                if (isset($cur[$id]) && $cur[$id]['q']['type'] === $q['type']) {
                    $t = &$cur[$id];
                } elseif (isset($cur[$id])) {
                    $k = $id.'|'.$q['type'];
                    $old[$k] ??= ['q' => $q, 'no' => $no[$id], 'state' => '旧题型', 'versions' => [], 'gone' => []];
                    $t = &$old[$k];
                } else {
                    $k = $id.'|'.$q['type'];
                    $gone[$k] ??= ['q' => $q, 'no' => '原第 '.$vno[$id].' 题', 'state' => '已删除', 'versions' => [], 'gone' => []];
                    $t = &$gone[$k];
                }
                $t['versions'][] = $v;
                foreach (['options', 'rows'] as $part) {
                    $have = array_column($t['q'][$part] ?? [], 'id');
                    foreach ($q[$part] ?? [] as $o) {
                        if (! in_array($o['id'], $have, true)) {
                            $t['q'][$part][] = $o;
                            $t['gone'][$o['id']] = true;
                        }
                    }
                }
                if (T::FILE === $q['type']) {
                    $t['q']['props']['maxCount'] = max((int) ($t['q']['props']['maxCount'] ?? 1), (int) ($q['props']['maxCount'] ?? 1));
                }
                unset($t);
            }
        }

        return [...array_values($cur), ...array_values($old), ...array_values($gone)];
    }

    /**
     * 一道题占哪几列。k = 取值方式，见 cell()
     *
     * @param  array<string, mixed>  $b
     * @return list<array<string, mixed>>
     */
    private function columns(array $b, bool $expanded, bool $links): array
    {
        $q = $b['q'];
        $type = $q['type'];
        $tag = $b['state'] === '现在的题' ? '' : ($b['state'] === '旧题型' ? '（旧题型：'.QuestionSheet::LABELS[$type].'）' : '（已删除）');
        $h = $b['no'].'. '.mb_substr(QuestionSheet::line($q['title']), 0, 80).$tag;
        $short = str_starts_with($b['no'], '原') ? $b['no'] : "第 {$b['no']} 题";
        $name = fn (array $o) => QuestionSheet::line($o['label']).(isset($b['gone'][$o['id']]) ? '（已删除）' : '');
        $col = fn (string $head, string $k, array $x = []) => ['h' => $head, 'k' => $k, 'id' => $q['id'], 'type' => $type] + $x;
        $unit = (string) ($q['props']['unit'] ?? '');
        $fills = array_values(array_filter($q['options'] ?? [], fn ($o) => $o['allowInput'] ?? false));

        if (in_array($type, T::WITH_FILES, true)) {
            if (! $links) {
                return [$col($h, 'text')];
            }
            $max = $type === T::SIGNATURE ? 1 : max(1, (int) ($q['props']['maxCount'] ?? 1));

            return array_map(fn ($i) => $col($max > 1 ? "{$h}·附件".($i + 1) : $h, 'file', ['i' => $i]), range(0, $max - 1));
        }
        if (in_array($type, [T::NUMBER, T::RATING, T::NPS, T::SLIDER], true)) {
            return [$col($h.($unit !== '' ? "（单位：{$unit}）" : ''), 'num')];
        }
        if ($type === T::DATE) {
            return [$col($h, 'date')];
        }
        if ($type === T::TEXT && ($q['props']['format'] ?? '') === 'number') {
            return [$col($h, 'num')];
        }
        if (! $expanded) {
            return [$col($h, 'text')];
        }
        $out = match ($type) {
            T::CHECKBOX => array_map(fn ($o) => $col("{$h}·".$name($o), 'picked', ['o' => $o['id']]), $q['options'] ?? []),
            T::MATRIX_RADIO => array_map(fn ($r) => $col("{$h}·".$name($r), 'mradio', ['r' => $r['id']]), $q['rows'] ?? []),
            T::MATRIX_CHECKBOX => array_merge(...array_map(fn ($r) => array_map(
                fn ($o) => $col("{$h}·".$name($r).'·'.$name($o), 'mpicked', ['r' => $r['id'], 'o' => $o['id']]), $q['options'] ?? []), $q['rows'] ?? []) ?: [[]]),
            T::SORT => array_map(fn ($r) => $col("{$h}·".$name($r).'（名次）', 'rank', ['r' => $r['id']]), $q['rows'] ?? []),
            T::BLANK => array_map(fn ($r) => $col("{$h}·".$name($r), 'part', ['r' => $r['id']]), $q['rows'] ?? []),
            T::CONTACT => array_map(fn ($f) => $col("{$h}·".array_search($f, QuestionSheet::CONTACT, true), 'part', ['r' => $f]), array_values(QuestionSheet::CONTACT)),
            default => [$col($h, $fills === [] ? 'text' : 'plain')],
        };
        if ($type === T::CONTACT) {
            // 只留勾选过的字段
            $fields = (array) ($q['props']['fields'] ?? []);
            $out = array_values(array_filter($out, fn ($c) => in_array($c['r'], $fields, true)));
        }
        if ($fills !== []) {
            $out[] = $col("{$short}·其他内容".$tag, 'others');
        }

        return $out;
    }

    /** @param  array<string, mixed>  $c @param  array<string, mixed>  $answers */
    private function cell(array $c, array $answers, SurveyResponse $r, VersionBook $book, int $v, ?\Closure $link): mixed
    {
        $a = $answers[$c['id']] ?? null;
        if ($a === null || $a === '' || $a === []) {
            return null;
        }
        // 这份答卷当时的题。题型和这一列不同，说明答案在另一列
        $def = $book->question($v, $c['id']);
        if ($def !== null && $def['type'] !== $c['type']) {
            return null;
        }
        if (! AnswerShape::fits($c['type'], $a)) {
            // 只会出现在没有留底的旧版答卷：照原样给文字，不丢
            return in_array($c['k'], ['text', 'plain', 'num', 'date'], true) ? AnswerFormatter::loose($def ?? [], $a) : null;
        }
        $def ??= ['type' => $c['type']];
        $label = function (string $part, mixed $id) use ($def): string {
            foreach ($def[$part] ?? [] as $o) {
                if ((string) $o['id'] === (string) $id) {
                    return (string) $o['label'];
                }
            }

            return (string) $id;
        };

        switch ($c['k']) {
            case 'num':
                $s = (string) $a;

                return is_numeric($a) && (! is_string($a) || preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $s) === 1) ? 0 + $a : $s;
            case 'date':
                return strlen((string) $a) > 10 ? XlsxBook::dateTime((string) $a) : XlsxBook::date((string) $a);
            case 'plain':
                return AnswerFormatter::toText($def, $a);
            case 'others':
                $o = $r->others[$c['id']] ?? [];

                return count($o) > 1 ? implode('；', array_map(fn ($k, $t) => $label('options', $k).'：'.$t, array_keys($o), $o)) : (array_values($o)[0] ?? null);
            case 'picked':
                return in_array($c['o'], $a, true) ? 1 : null;
            case 'mradio':
                return isset($a[$c['r']]) ? $label('options', $a[$c['r']]) : null;
            case 'mpicked':
                return in_array($c['o'], $a[$c['r']] ?? [], true) ? 1 : null;
            case 'rank':
                $i = array_search($c['r'], $a, true);

                return $i === false ? null : $i + 1;
            case 'part':
                return isset($a[$c['r']]) ? (string) $a[$c['r']] : null;
            case 'file':
                $f = $a[$c['i']] ?? null;

                return $f === null || $link === null ? null : ['v' => $c['type'] === T::SIGNATURE ? '已签名' : (string) ($f['name'] ?? $f['file_id']), 'link' => $link((string) $f['file_id'])];
            default:
                return AnswerFormatter::toText($def, $a, $r->others[$c['id']] ?? []);
        }
    }

    /** @param  array<string, mixed>  $s  StatsBuilder 的结果 @param  array<string, mixed>  $schema */
    private function statsSheet(XlsxBook $x, array $s, string $range, int $n, array $schema): void
    {
        $x->sheet('统计汇总', ['widths' => [46, 14, 14, 14, 14, 14, 14], 'freeze' => false]);
        $h = XlsxBook::S_HEADER;
        $x->row(['统计汇总'], $h);
        $x->row(['导出时间', XlsxBook::dateTime(now()->format('Y-m-d H:i:s'))]);
        $x->row(['范围', $range]);
        $x->row(['份数', $n]);
        $x->row(['平均填写用时（秒）', $s['avg_duration_sec']]);
        if (($e = $s['exam']) !== null) {
            $x->row([]);
            $x->row(['考试成绩'], $h);
            foreach (['满分' => 'total_score', '及格分' => 'pass_score', '已判分份数' => 'graded', '平均分' => 'avg', '最高分' => 'max', '最低分' => 'min', '及格人数' => 'pass_count', '及格率（%）' => 'pass_rate'] as $k => $f) {
                $x->row([$k, $e[$f]]);
            }
            $x->row(['得分率', '人数'], $h);
            foreach ($e['bands'] as $b) {
                $x->row([$b['label'], $b['count']]);
            }
        }
        $no = QuestionSheet::numbers($schema['questions'] ?? []);
        foreach ($s['questions'] as $q) {
            $x->row([]);
            $x->row([$no[$q['id']].'. '.QuestionSheet::line($q['title']).'　['.QuestionSheet::LABELS[$q['type']].']', '有效填写', $q['answered']], $h);
            if (($q['mismatched'] ?? 0) > 0) {
                $x->row(["另有 {$q['mismatched']} 份是改题型之前填的，没有计入，见「答卷」表的旧题型列"]);
            }
            if (isset($q['options'])) {
                $x->row(['选项', '人数', '占比（%）']);
                foreach ($q['options'] as $o) {
                    $x->row([$o['label'], $o['count'], $o['percent']]);
                }
            } elseif (isset($q['columns'])) {
                $x->row(['', ...array_column($q['columns'], 'label')]);
                foreach ($q['rows'] as $r) {
                    $x->row([$r['label'], ...array_column($r['cells'], 'count')]);
                }
            } elseif (isset($q['distribution'])) {
                $x->row(['平均', $q['avg']]);
                foreach (['合计' => 'sum', '最小' => 'min', '最大' => 'max'] as $k => $f) {
                    if (isset($q[$f])) {
                        $x->row([$k, $q[$f]]);
                    }
                }
                if (isset($q['nps'])) {
                    $x->row(['NPS 得分', $q['nps']['score']]);
                    $x->row(['推荐者（9～10）', $q['nps']['promoters']]);
                    $x->row(['中立者（7～8）', $q['nps']['passives']]);
                    $x->row(['贬损者（0～6）', $q['nps']['detractors']]);
                }
                $x->row(['数值', '人数']);
                foreach ($q['distribution'] as $d) {
                    $x->row([$d['value'], $d['count']]);
                }
            } elseif (isset($q['rows'])) {
                $x->row(['项目', '平均名次', '排第一的人数']);
                foreach ($q['rows'] as $r) {
                    $x->row([$r['label'], $r['avg_rank'], $r['first_count']]);
                }
            }
            if (isset($q['exam'])) {
                $x->row(['答对 / 部分对 / 答错', $q['exam']['right'], $q['exam']['partial'], $q['exam']['wrong'], '正确率（%）', $q['exam']['correct_rate']]);
            }
        }
    }

    /** @param  list<array<string, mixed>>  $blocks */
    private function questionSheet(XlsxBook $x, array $blocks): void
    {
        $x->sheet('题目对照', ['widths' => [14, 12, 50, 40, 30, 14, 12]]);
        $x->row(['题号', '题型', '题目', '选项', '行/项目', '答卷所属版本', '状态'], XlsxBook::S_HEADER);
        foreach ($blocks as $b) {
            $list = fn (string $p) => implode("\n", array_map(fn ($o) => QuestionSheet::line($o['label']).(isset($b['gone'][$o['id']]) ? '（已删除）' : ''), $b['q'][$p] ?? []));
            $x->row([$b['no'], QuestionSheet::LABELS[$b['q']['type']], $b['q']['title'], $list('options'), $list('rows'), implode('、', $b['versions']), $b['state']], XlsxBook::S_WRAP);
        }
    }
}
