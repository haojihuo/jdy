<?php

namespace App\Survey;

use App\Models\Survey;
use App\Models\SurveyResponse;
use Illuminate\Database\Eloquent\Builder;

/**
 * 统计汇总：逐题分布 / 均值 / NPS / 矩阵交叉 / 排序平均名次 / 文本样例 + 日回收趋势。
 * 一次把答卷流过去算完（chunk），千级答卷毫秒级；按发布版 schema 统计，旧版本答卷里对不上的题 / 选项忽略。
 */
final class StatsBuilder
{
    /**
     * @param  Builder<SurveyResponse>|null  $query  只统计其中一部分（导出时按筛选范围）；null = 全部
     * @return array<string, mixed>
     */
    public function build(Survey $survey, ?Builder $query = null, ?VersionBook $book = null): array
    {
        $book ??= new VersionBook($survey);
        $schema = $survey->published_schema ?? $survey->schema;
        $questions = array_values(array_filter($schema['questions'] ?? [], fn ($q) => QuestionType::isAnswerable($q['type'])));

        $acc = [];
        foreach ($questions as $q) {
            $acc[$q['id']] = $this->emptyAcc($q);
        }

        $total = 0;
        $durationSum = 0;
        $durationN = 0;
        $byDay = [];
        $byHour = array_fill(0, 24, 0);
        $today = date('Y-m-d');
        $todayCount = 0;
        $loginCount = 0;
        $isExam = ExamScorer::enabled($schema);
        $examTotal = ExamScorer::totalScore($schema);
        $passScore = (float) ($schema['exam']['passScore'] ?? 0);
        $scores = [];
        $right = [];

        ($query ?? $survey->responses()->getQuery())->reorder()->orderBy('id')->chunk(500, function ($rows) use (&$acc, $questions, $book, &$total, &$durationSum, &$durationN, &$byDay, &$byHour, $today, &$todayCount, &$loginCount, $isExam, &$scores, &$right): void {
            /** @var SurveyResponse $r */
            foreach ($rows as $r) {
                $total++;
                if ($isExam && $r->score !== null) {
                    $scores[] = (float) $r->score;
                    foreach ($r->exam_result ?? [] as $qid => $it) {
                        $st = (string) ($it['status'] ?? '');
                        $right[$qid][$st] = ($right[$qid][$st] ?? 0) + 1;
                    }
                }
                if ($r->duration_sec > 0) {
                    $durationSum += $r->duration_sec;
                    $durationN++;
                }
                $day = $r->submitted_at->format('Y-m-d');
                $byDay[$day] = ($byDay[$day] ?? 0) + 1;
                $byHour[(int) $r->submitted_at->format('G')]++;
                if ($day === $today) {
                    $todayCount++;
                }
                if ($r->user_id) {
                    $loginCount++;
                }
                $answers = $r->answers ?? [];
                $others = $r->others ?? [];
                foreach ($questions as $q) {
                    $qid = $q['id'];
                    if (! array_key_exists($qid, $answers)) {
                        continue;
                    }
                    // 改题型之前填的答案不能按新题型算，单独数出来
                    $was = $book->question((int) $r->version, $qid)['type'] ?? $q['type'];
                    if ($was !== $q['type'] || ! AnswerShape::fits($q['type'], $answers[$qid])) {
                        $acc[$qid]['mismatched']++;

                        continue;
                    }
                    $this->accumulate($acc[$qid], $q, $answers[$qid], $others[$qid] ?? [], $r);
                }
            }
        });

        $items = [];
        foreach ($questions as $q) {
            $item = $this->finish($acc[$q['id']], $q);
            if (isset($right[$q['id']])) {
                $c = $right[$q['id']];
                $graded = array_sum($c);
                $item['exam'] = [
                    'max' => (float) ($q['exam']['score'] ?? 0),
                    'right' => $c['right'] ?? 0,
                    'partial' => $c['partial'] ?? 0,
                    'wrong' => ($c['wrong'] ?? 0) + ($c['blank'] ?? 0),
                    'correct_rate' => $graded > 0 ? round(($c['right'] ?? 0) * 100 / $graded, 1) : 0,
                    'answer' => ExamScorer::answerText($q),
                ];
            }
            $items[] = $item;
        }

        $exam = null;
        if ($isExam) {
            $n = count($scores);
            // 成绩分布：按得分率分 5 段
            $bands = ['0-59%' => 0, '60-69%' => 0, '70-79%' => 0, '80-89%' => 0, '90-100%' => 0];
            $pass = 0;
            foreach ($scores as $s) {
                $pct = $examTotal > 0 ? $s * 100 / $examTotal : 0;
                $key = $pct >= 90 ? '90-100%' : ($pct >= 80 ? '80-89%' : ($pct >= 70 ? '70-79%' : ($pct >= 60 ? '60-69%' : '0-59%')));
                $bands[$key]++;
                if ($s >= $passScore) {
                    $pass++;
                }
            }
            $exam = [
                'total_score' => $examTotal,
                'pass_score' => $passScore,
                'graded' => $n,
                'avg' => $n > 0 ? round(array_sum($scores) / $n, 1) : 0,
                'max' => $n > 0 ? max($scores) : 0,
                'min' => $n > 0 ? min($scores) : 0,
                'pass_count' => $pass,
                'pass_rate' => $n > 0 ? round($pass * 100 / $n, 1) : 0,
                'bands' => array_map(fn ($k, $v) => ['label' => $k, 'count' => $v], array_keys($bands), array_values($bands)),
            ];
        }

        // 趋势：最近 30 天逐日（没答卷的天补 0）
        $trend = [];
        for ($i = 29; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-{$i} days"));
            $trend[] = ['date' => $d, 'count' => $byDay[$d] ?? 0];
        }

        return [
            'total' => $total,
            'today' => $todayCount,
            'avg_duration_sec' => $durationN > 0 ? (int) round($durationSum / $durationN) : 0,
            'login_count' => $loginCount,
            'first_at' => $byDay === [] ? null : min(array_keys($byDay)),
            'last_at' => $survey->last_response_at?->toDateTimeString(),
            'trend' => $trend,
            'by_hour' => $byHour,
            'exam' => $exam,
            'questions' => $items,
        ];
    }

    /**
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private function emptyAcc(array $q): array
    {
        $a = ['answered' => 0, 'mismatched' => 0, 'counts' => [], 'others' => [], 'sum' => 0.0, 'dist' => [], 'matrix' => [], 'rank_sum' => [], 'first' => [], 'samples' => []];
        foreach ($q['options'] ?? [] as $o) {
            $a['counts'][$o['id']] = 0;
        }
        foreach ($q['rows'] ?? [] as $r) {
            $a['matrix'][$r['id']] = array_fill_keys(array_map(fn ($o) => $o['id'], $q['options'] ?? []), 0);
            $a['rank_sum'][$r['id']] = 0;
            $a['first'][$r['id']] = 0;
        }

        return $a;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $q
     * @param  array<string, string>  $others
     */
    private function accumulate(array &$a, array $q, mixed $v, array $others, SurveyResponse $r): void
    {
        $a['answered']++;
        switch ($q['type']) {
            case QuestionType::RADIO:
            case QuestionType::SELECT:
            case QuestionType::JUDGE:
            case QuestionType::SCALE:
                if (is_string($v) && isset($a['counts'][$v])) {
                    $a['counts'][$v]++;
                }
                break;
            case QuestionType::CHECKBOX:
                foreach ((array) $v as $o) {
                    if (is_string($o) && isset($a['counts'][$o])) {
                        $a['counts'][$o]++;
                    }
                }
                break;
            case QuestionType::RATING:
            case QuestionType::NPS:
            case QuestionType::SLIDER:
            case QuestionType::NUMBER:
                if (is_numeric($v)) {
                    $a['sum'] += (float) $v;
                    $key = (string) $v;
                    $a['dist'][$key] = ($a['dist'][$key] ?? 0) + 1;
                }
                break;
            case QuestionType::MATRIX_RADIO:
                foreach ((array) $v as $rid => $cid) {
                    if (isset($a['matrix'][$rid][$cid])) {
                        $a['matrix'][$rid][$cid]++;
                    }
                }
                break;
            case QuestionType::MATRIX_CHECKBOX:
                foreach ((array) $v as $rid => $cids) {
                    foreach ((array) $cids as $cid) {
                        if (isset($a['matrix'][$rid][$cid])) {
                            $a['matrix'][$rid][$cid]++;
                        }
                    }
                }
                break;
            case QuestionType::SORT:
                foreach (array_values((array) $v) as $i => $rid) {
                    if (isset($a['rank_sum'][$rid])) {
                        $a['rank_sum'][$rid] += $i + 1;
                        if ($i === 0) {
                            $a['first'][$rid]++;
                        }
                    }
                }
                break;
            default:
                if (count($a['samples']) < 10) {
                    $a['samples'][] = [
                        'response_id' => $r->id,
                        'text' => AnswerFormatter::toText($q, $v),
                        'submitted_at' => $r->submitted_at->toDateTimeString(),
                    ];
                }
        }
        foreach ($others as $oid => $txt) {
            if (count($a['others'][$oid] ?? []) < 20) {
                $a['others'][$oid][] = $txt;
            }
        }
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $q
     * @return array<string, mixed>
     */
    private function finish(array $a, array $q): array
    {
        $n = $a['answered'];
        $out = [
            'id' => $q['id'],
            'type' => $q['type'],
            'title' => $q['title'],
            'answered' => $n,
            'mismatched' => $a['mismatched'],
        ];
        switch ($q['type']) {
            case QuestionType::RADIO:
            case QuestionType::SELECT:
            case QuestionType::JUDGE:
            case QuestionType::SCALE:
            case QuestionType::CHECKBOX:
                $out['options'] = array_map(fn ($o) => [
                    'id' => $o['id'],
                    'label' => $o['label'],
                    'count' => $a['counts'][$o['id']] ?? 0,
                    'percent' => $n > 0 ? round(($a['counts'][$o['id']] ?? 0) * 100 / $n, 1) : 0,
                    'others' => $a['others'][$o['id']] ?? [],
                ], $q['options'] ?? []);
                break;
            case QuestionType::RATING:
            case QuestionType::NPS:
            case QuestionType::SLIDER:
            case QuestionType::NUMBER:
                $out['avg'] = $n > 0 ? round($a['sum'] / $n, 2) : 0;
                $dist = [];
                if ($q['type'] === QuestionType::SLIDER || $q['type'] === QuestionType::NUMBER) {
                    ksort($a['dist'], SORT_NUMERIC);
                    foreach ($a['dist'] as $k => $c) {
                        $dist[] = ['value' => (float) $k, 'count' => $c];
                    }
                    if ($q['type'] === QuestionType::NUMBER && $a['dist'] !== []) {
                        $keys = array_map('floatval', array_keys($a['dist']));
                        $out['min'] = min($keys);
                        $out['max'] = max($keys);
                        $out['sum'] = round($a['sum'], 2);
                        // 取值过多时只给出现最多的 30 个，避免柱状图挤成一片
                        if (count($dist) > 30) {
                            usort($dist, fn ($x, $y) => $y['count'] <=> $x['count']);
                            $dist = array_slice($dist, 0, 30);
                            usort($dist, fn ($x, $y) => $x['value'] <=> $y['value']);
                        }
                    }
                } else {
                    $max = $q['type'] === QuestionType::NPS ? 10 : (int) ($q['props']['max'] ?? 5);
                    $min = $q['type'] === QuestionType::NPS ? 0 : 1;
                    for ($i = $min; $i <= $max; $i++) {
                        $c = $a['dist'][(string) $i] ?? 0;
                        $dist[] = ['value' => $i, 'count' => $c, 'percent' => $n > 0 ? round($c * 100 / $n, 1) : 0];
                    }
                }
                $out['distribution'] = $dist;
                if ($q['type'] === QuestionType::NPS && $n > 0) {
                    $pro = 0;
                    $det = 0;
                    foreach ($a['dist'] as $k => $c) {
                        if ((int) $k >= 9) {
                            $pro += $c;
                        } elseif ((int) $k <= 6) {
                            $det += $c;
                        }
                    }
                    $out['nps'] = [
                        'score' => (int) round(($pro - $det) * 100 / $n),
                        'promoters' => $pro,
                        'passives' => $n - $pro - $det,
                        'detractors' => $det,
                    ];
                }
                break;
            case QuestionType::MATRIX_RADIO:
            case QuestionType::MATRIX_CHECKBOX:
                $out['columns'] = array_map(fn ($o) => ['id' => $o['id'], 'label' => $o['label']], $q['options'] ?? []);
                $out['rows'] = array_map(function ($r) use ($a, $q) {
                    $counts = $a['matrix'][$r['id']] ?? [];
                    $rowTotal = array_sum($counts);

                    return [
                        'id' => $r['id'],
                        'label' => $r['label'],
                        'cells' => array_map(fn ($o) => [
                            'count' => $counts[$o['id']] ?? 0,
                            'percent' => $rowTotal > 0 ? round(($counts[$o['id']] ?? 0) * 100 / $rowTotal, 1) : 0,
                        ], $q['options'] ?? []),
                    ];
                }, $q['rows'] ?? []);
                break;
            case QuestionType::SORT:
                $rows = array_map(fn ($r) => [
                    'id' => $r['id'],
                    'label' => $r['label'],
                    'avg_rank' => $n > 0 ? round(($a['rank_sum'][$r['id']] ?? 0) / $n, 2) : 0,
                    'first_count' => $a['first'][$r['id']] ?? 0,
                ], $q['rows'] ?? []);
                usort($rows, fn ($x, $y) => $x['avg_rank'] <=> $y['avg_rank']);
                $out['rows'] = $rows;
                break;
            default:
                $out['samples'] = $a['samples'];
        }

        return $out;
    }
}
