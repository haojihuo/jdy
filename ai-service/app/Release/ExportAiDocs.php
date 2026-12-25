<?php

namespace App\Release;

use App\Models\AiExpert;
use App\Models\AiExpertKnowledge;
use App\Models\AiExpertPack;
use App\Models\AiReport;
use Illuminate\Support\Facades\Storage;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Secrets;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;

/** AI 报告（Word 和文字版）、AI 专家的资料（正文、原件、整理后的内容）。平台自带的专家不是客户的，不放。 */
class ExportAiDocs
{
    private const STATUS = ['queued' => '排队中', 'running' => '生成中', 'done' => '做好了', 'failed' => '没做成'];

    public function run(Job $job): void
    {
        $dirs = array_column($job->shared('systems'), 'dir', 'id');
        $job->each('aidocs', static function () use ($job): array {
            $out = AiReport::query()->where('company_id', $job->company)->exists() ? [['reports' => 1]] : [];
            foreach (AiExpert::query()->where('company_id', $job->company)->orderBy('id')->pluck('id') as $id) {
                $out[] = ['expert' => (int) $id];
            }

            return $out;
        }, fn (array $u, Unit $out) => isset($u['expert']) ? $this->expert($job, $u['expert'], $out) : $this->reports($job, $dirs, $out));
    }

    public function estimate(Job $job): int
    {
        $experts = AiExpert::query()->where('company_id', $job->company)->pluck('id');

        return AiReport::query()->where('company_id', $job->company)->count() * 262144 + AiExpertKnowledge::query()->whereIn('expert_id', $experts)->count() * 262144;
    }

    /** @param array<int, string> $dirs */
    private function reports(Job $job, array $dirs, Unit $out): void
    {
        $tz = (string) config('app.timezone');
        $who = $job->shared('people')['user'] ?? [];
        $wb = new Workbook($out->file('AI 资料/报告清单.xlsx'));
        $wb->sheet('报告', ['标题', '系统', '要求', '状态', '谁做的', '什么时候做的', '文件']);
        $used = [];
        $n = 0;
        foreach (AiReport::query()->where('company_id', $job->company)->where('created_at', '<=', $job->cutoffAt($tz))->orderBy('id')->pluck('id') as $id) {
            $job->tick();
            $r = AiReport::query()->where('company_id', $job->company)->find($id);
            if ($r === null) {
                continue;
            }
            $sys = $dirs[(int) $r->system_app_id] ?? '系统已删除';
            $file = '';
            if ((string) $r->markdown !== '') {
                $name = 'AI 资料/报告/'.Names::unique($used, Names::clean($r->title, '报告'.$id, 60).'-'.$id);
                $file = $name.'.docx';
                self::put($out->file($name.'.md'), (string) $r->markdown);
                // 路径是程序自己写进库里的，仍只认这家自己的目录
                $from = (string) $r->docx_path;
                $h = Names::safe($from) && str_contains('/'.$from, '/ai-reports/'.$job->company.'/') ? Storage::disk('local')->readStream($from) : null;
                if (is_resource($h)) {
                    Fs::pump($h, $out->file($file), $job->tick(...));
                    fclose($h);
                } else {
                    $out->missing($file, (string) $r->title, 'AI 报告', 'Word 文件找不到了，文字版还在');
                    $file = $name.'.md';
                }
                $n++;
            }
            $wb->row(0, [$r->title, $sys, $r->prompt, self::STATUS[$r->status] ?? $r->status, $who['u'.$r->user_id] ?? '', Job::time($r->getRawOriginal('created_at'), $tz), $file]);
        }
        $wb->close();
        $out->add('aireports', $n);
    }

    private function expert(Job $job, int $id, Unit $out): void
    {
        $x = AiExpert::query()->where('company_id', $job->company)->findOrFail($id);
        $tz = (string) config('app.timezone');
        $dir = 'AI 资料/专家/'.Names::clean($x->name, '专家', 40).'-'.$id;
        $wb = new Workbook($out->file($dir.'/说明.xlsx'));
        $wb->sheet('专家', ['名称', '说明', '怎么回答问题', '启用']);
        $wb->row(0, [$x->name, $x->description, $x->persona, $x->status === 'active']);
        $wb->sheet('资料', ['标题', '原文件名', '什么时候加的', '正文', '原件']);
        $used = [];
        foreach (AiExpertKnowledge::query()->where('expert_id', $id)->orderBy('id')->pluck('id') as $kid) {
            $job->tick();
            $k = AiExpertKnowledge::query()->where('expert_id', $id)->find($kid);
            if ($k === null) {
                continue;
            }
            $text = $file = '';
            if ((string) $k->raw_text !== '') {
                $text = $dir.'/正文/'.Names::unique($used, Names::clean($k->title, '资料'.$kid, 60).'.txt');
                self::put($out->file($text), "\xEF\xBB\xBF".$k->raw_text);
            }
            if ((int) $k->oss_file_id > 0) {
                $file = $dir.'/原件/'.$kid.'-'.Names::clean($k->file_name, '原件', 80);
                $out->attach($file, 'id', (int) $k->oss_file_id, (string) $k->file_name, 'AI 专家资料 / '.$x->name);
            }
            $wb->row(1, [$k->title, $k->file_name, Job::time($k->getRawOriginal('created_at'), $tz), $text, $file]);
            $out->add('aidocs', 1);
        }
        $wb->close();
        $pack = AiExpertPack::query()->where('expert_id', $id)->where('is_current', true)->orderByDesc('version')->first();
        if ($pack !== null) {
            Fs::putJson($out->file($dir.'/整理后的内容.json'), Secrets::strip($pack->pack_json));
        }
        $out->add('aiexperts', 1);
    }

    private static function put(string $file, string $s): void
    {
        $h = Fs::open($file, 'wb');
        Fs::write($h, $s);
        Fs::close($h);
    }
}
