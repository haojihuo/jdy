<?php

namespace App\Release;

use App\Models\SurveyFile;
use App\Models\Survey;
use App\Models\SurveyResponse;
use App\Survey\AnswerFormatter;
use App\Survey\QuestionType;
use Illuminate\Support\Facades\Storage;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use RuntimeException;

/** 问卷：每份一个 xlsx（答卷、题目）、一个原始数据、答卷附件。每条查询都带企业号。问卷设置（访问密码等）不放。 */
class ExportSurveys
{
    private const STATUS = ['draft' => '草稿', 'published' => '收集中', 'paused' => '已暂停', 'ended' => '已结束'];

    protected int $maxRows = 100000;

    public function run(Job $job): void
    {
        $job->each('survey', static function () use ($job): array {
            $used = $out = [];
            foreach (Survey::query()->where('company_id', $job->company)->where('created_at', '<=', $job->cutoffAt((string) config('app.timezone')))->orderBy('id')->get(['id', 'title']) as $s) {
                $out[] = ['id' => (int) $s->id, 'dir' => Names::unique($used, Names::clean($s->title, '问卷'.$s->id, 40))];
            }

            return $out;
        }, fn (array $u, Unit $out) => $this->survey($job, $u, $out));
    }

    public function estimate(Job $job): int
    {
        return (int) SurveyFile::query()->where('company_id', $job->company)->sum('size') * 2
            + SurveyResponse::query()->where('company_id', $job->company)->count() * 8192;
    }

    /** @param array{id: int, dir: string} $u */
    private function survey(Job $job, array $u, Unit $out): void
    {
        $survey = Survey::query()->where('company_id', $job->company)->find($u['id']);
        if ($survey === null) {
            return; // 列清单之后被删了
        }
        $tz = (string) config('app.timezone');
        $schema = (array) ($survey->published_schema ?? $survey->schema ?? []);
        $questions = array_values(array_filter((array) ($schema['questions'] ?? $schema['items'] ?? []), static fn (mixed $q): bool => is_array($q) && isset($q['id'], $q['type']) && QuestionType::isAnswerable((string) $q['type'])));
        $all = static fn () => SurveyResponse::query()->where('company_id', $job->company)->where('survey_id', $u['id'])->where('created_at', '<=', $job->cutoffAt($tz));
        $before = $all()->count();
        $raw = Fs::open($out->file('问卷/'.$u['dir'].'.ndjson'), 'wb');
        Fs::line($raw, ['说明' => '第一行是题目，从第二行起一行一份答卷', '问卷' => $survey->title, '状态' => self::STATUS[$survey->status] ?? $survey->status,
            '题目' => array_map(static fn (array $q): array => ['id' => $q['id'], 'type' => $q['type'], 'title' => $q['title'] ?? '', 'options' => $q['options'] ?? [], 'rows' => $q['rows'] ?? []], $questions)]);
        $wb = null;
        $books = $n = $last = 0;
        do {
            $rows = $all()->where('id', '>', $last)->orderBy('id')->limit($job->batch)->get();
            $files = SurveyFile::query()->where('company_id', $job->company)->where('survey_id', $u['id'])->whereIn('response_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('response_id');
            foreach ($rows as $r) {
                $last = (int) $r->id;
                if ($wb === null || $wb->rows(0) >= $this->maxRows) {
                    $wb?->close();
                    $wb = $this->book($out, $u['dir'], ++$books, $questions, $survey);
                }
                $used = $paths = [];
                foreach ($files[$last] ?? [] as $f) {
                    $path = $this->file($job, $u['dir'], $last, $f, $used, $out);
                    if ($path !== null) {
                        $paths[(string) $f->question_id][] = $path;
                    }
                }
                $line = [$last, Job::time($r->submitted_at, $tz), (int) $r->duration_sec, $r->user_name ?? ($r->user_id ? '员工' : '匿名'), $r->ip, $r->score === null ? null : (float) $r->score];
                foreach ($questions as $q) {
                    $line[] = in_array($q['type'], QuestionType::WITH_FILES, true) ? implode("\n", $paths[(string) $q['id']] ?? [])
                        : AnswerFormatter::toText($q, $r->answers[$q['id']] ?? null, (array) ($r->others[$q['id']] ?? []));
                }
                $wb->row(0, $line);
                Fs::line($raw, ['答卷编号' => $last, 'submitted_at' => Job::time($r->submitted_at, $tz), 'user' => $r->user_name, 'answers' => $r->answers, 'others' => $r->others, 'score' => $r->score, 'files' => (object) $paths]);
                $n++;
            }
            if ($rows->isNotEmpty()) {
                $job->pace();
            }
        } while ($rows->count() === $job->batch);
        ($wb ?? $this->book($out, $u['dir'], 1, $questions, $survey))->close();
        Fs::close($raw);
        if ($n > $before || $n < $all()->count()) {
            throw new RuntimeException('export: response count mismatch');
        }
        $out->add('surveys', 1);
        $out->add('responses', $n);
        $out->counted('问卷', $survey->title, $n);
    }

    /** @param list<array<string, mixed>> $questions */
    private function book(Unit $out, string $dir, int $n, array $questions, Survey $survey): Workbook
    {
        $wb = new Workbook($out->file('问卷/'.$dir.($n > 1 ? '-'.$n : '').'.xlsx'));
        $head = ['答卷编号', '提交时间', '用时（秒）', '填写人', 'IP', '得分'];
        foreach ($questions as $i => $q) {
            $head[] = ($i + 1).'. '.($q['title'] ?? '');
        }
        $wb->sheet('答卷', $head);
        $s = $wb->sheet('题目', ['第几题', '题目', '选项']);
        foreach ($questions as $i => $q) {
            $wb->row($s, [$i + 1, (string) ($q['title'] ?? ''), implode('；', array_filter(array_map(static fn (mixed $o): string => (string) ($o['label'] ?? ''), (array) ($q['options'] ?? []))))]);
        }
        $wb->row($s, []);
        $wb->row($s, ['问卷状态', self::STATUS[$survey->status] ?? $survey->status]);

        return $wb;
    }

    /** @param array<string, true> $used @return string|null 包内路径；null = 文件已经不在了 */
    private function file(Job $job, string $dir, int $response, SurveyFile $f, array &$used, Unit $out): ?string
    {
        $path = '问卷/'.$dir.'-附件/'.$response.'/'.Names::unique($used, Names::clean($f->name, '附件', 80));
        $disk = Storage::disk((string) config('survey.disk'));
        $in = ! str_contains((string) $f->path, '..') && $disk->exists((string) $f->path) ? $disk->readStream((string) $f->path) : null;
        if (! is_resource($in)) {
            $out->missing($path, (string) $f->name, $dir.' / 答卷 '.$response, '文件已经不在服务器上');

            return null;
        }
        try {
            Fs::pump($in, $out->file($path), $job->tick(...));
        } finally {
            fclose($in);
        }
        $out->add('files', 1);

        return $path;
    }
}
