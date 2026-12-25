<?php

namespace App\Release;

use Illuminate\Support\Facades\DB;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Secrets;
use Jdy2\Release\Export\Unit;

/** 自定义页面：每个页面当前这一版的内容和数据清单。每条查询都带企业号。 */
class ExportPages
{
    public function run(Job $job): void
    {
        $dirs = array_column($job->shared('systems'), 'dir', 'id');
        $job->each('pages', static function () use ($job, $dirs): array {
            $used = $out = [];
            foreach (DB::table('pg_pages')->where('company_id', $job->company)->where('created_at', '<=', $job->cutoffAt((string) config('app.timezone')))->orderBy('id')->get(['id', 'name', 'system_id']) as $p) {
                if (isset($dirs[(int) $p->system_id])) { // 系统已删除（留底里）的不放
                    $out[] = ['id' => (int) $p->id, 'dir' => Names::unique($used, $dirs[(int) $p->system_id].'-'.Names::clean($p->name, '页面'.$p->id, 40))];
                }
            }

            return $out;
        }, static function (array $u, Unit $out) use ($job): void {
            $p = DB::table('pg_pages')->where('company_id', $job->company)->where('id', $u['id'])->first();
            $v = $p === null ? null : DB::table('pg_versions')->where('company_id', $job->company)->where('page_id', $u['id'])->where('id', $p->current_version_id ?? $p->published_version_id)->first();
            if ($v === null) {
                return; // 建了页面还没有内容
            }
            self::put($out->file('页面和文档/页面/'.$u['dir'].'/页面内容.jsx'), (string) $v->source);
            Fs::putJson($out->file('页面和文档/页面/'.$u['dir'].'/说明.json'), [
                '页面' => $p->name, '状态' => $p->status === 'published' ? '已发布' : '草稿', '版本' => (int) $v->version_no, '更新时间' => Job::time($v->created_at, (string) config('app.timezone')),
                '数据清单' => Secrets::strip(json_decode((string) $v->manifest, true) ?? []),
            ]);
            $out->add('pages', 1);
        });
    }

    public function estimate(Job $job): int
    {
        return DB::table('pg_pages')->where('company_id', $job->company)->count() * 65536;
    }

    private static function put(string $file, string $bytes): void
    {
        $h = Fs::open($file, 'wb');
        Fs::write($h, $bytes);
        Fs::close($h);
    }
}
