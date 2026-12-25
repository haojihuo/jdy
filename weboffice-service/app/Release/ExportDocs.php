<?php

namespace App\Release;

use App\Models\WebOfficeFile;
use App\Models\WebOfficeVersion;
use Illuminate\Support\Facades\Storage;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Unit;

/** 在线文档：每份最新一版的原文件。每条查询都带企业号，存放路径也要在这家自己的目录里。 */
class ExportDocs
{
    public function run(Job $job): void
    {
        $job->each('docs', static function () use ($job): array {
            $used = $out = [];
            foreach (WebOfficeFile::query()->where('company_id', $job->company)->where('created_at', '<=', $job->cutoffAt((string) config('app.timezone')))->orderBy('id')->get(['id', 'name']) as $f) {
                $out[] = ['id' => (int) $f->id, 'path' => '页面和文档/在线文档/'.Names::unique($used, Names::clean($f->name, '文档'.$f->id, 80))];
            }

            return $out;
        }, static function (array $u, Unit $out) use ($job): void {
            $f = WebOfficeFile::query()->where('company_id', $job->company)->find($u['id']);
            if ($f === null) {
                return;
            }
            $v = WebOfficeVersion::query()->where('file_id', $f->file_id)->orderByDesc('version')->first();
            $path = (string) ($v?->path ?? '');
            $disk = Storage::disk((string) config('weboffice.disk'));
            $in = str_starts_with($path, 'weboffice/'.$job->company.'/') && ! str_contains($path, '..') && $disk->exists($path) ? $disk->readStream($path) : null;
            if (! is_resource($in)) {
                $out->missing($u['path'], (string) $f->name, '在线文档', '文件已经不在服务器上');

                return;
            }
            try {
                Fs::pump($in, $out->file($u['path']), $job->tick(...));
            } finally {
                fclose($in);
            }
            $out->add('docs', 1);
        });
    }

    public function estimate(Job $job): int
    {
        return (int) WebOfficeFile::query()->where('company_id', $job->company)->sum('size') * 2;
    }
}
