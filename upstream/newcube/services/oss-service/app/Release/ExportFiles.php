<?php

namespace App\Release;

use App\Models\OssFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Unit;
use RuntimeException;

/**
 * 附件：先核对（是不是这家的、有多大），打包时再一卷一卷地取。
 *
 * 单据里写着的文件号是客户端存的，不能信：只认登记在这家企业名下的；别家的和不存在的说法一样，不让人试出来。
 */
class ExportFiles
{
    private const AI = ['ai-expert', 'ai-expert-knowledge', 'ai-knowledge'];

    public function run(Job $job): void
    {
        $job->each('resolve', static function () use ($job): array {
            $out = [];
            foreach (['forms', 'flows', 'tables', 'maps', 'site', 'aidocs', 'articles'] as $step) {
                foreach (glob($job->path('work/'.$step).'/u-*/refs.ndjson') ?: [] as $f) {
                    $out[] = ['refs' => substr($f, strlen($job->dir) + 1)];
                }
            }

            $out[] = ['loose' => 1];

            return $out;
        }, function (array $u, Unit $out) use ($job): void {
            if (isset($u['loose'])) {
                $this->loose($job, $out);

                return;
            }
            if (preg_match('#^work/(forms|flows|tables|maps|site|aidocs|articles)/u-\d{5}/refs\.ndjson$#', $u['refs']) !== 1) {
                throw new RuntimeException('export: bad unit');
            }
            $want = [];
            $h = Fs::open($out->sharedPath('found.ndjson'), 'wb');
            foreach (Fs::lines($job->path($u['refs'])) as $r) {
                $want[] = $r;
                if (count($want) >= $job->batch) {
                    $this->check($job, $want, $h, $out);
                    $want = [];
                    $job->pace();
                }
            }
            $this->check($job, $want, $h, $out);
            Fs::close($h);
        });
    }

    /** AI 资料里没有被哪份资料用到的文件：AI 那边不知道有它们，照这里的登记放，不能漏 */
    private function loose(Job $job, Unit $out): void
    {
        $used = [];
        foreach (glob($job->path('work/aidocs').'/u-*/refs.ndjson') ?: [] as $f) {
            foreach (Fs::lines($f) as $r) {
                $used[(int) $r['id']] = true;
            }
        }
        $h = Fs::open($out->sharedPath('found.ndjson'), 'wb');
        foreach (OssFile::query()->where('enterprise_id', $job->company)->whereNull('purged_at')->whereIn('biz_domain', self::AI)->orderBy('id')->get(['id', 'size', 'origin_filename']) as $f) {
            if (! isset($used[(int) $f->id])) {
                Fs::line($h, ['path' => 'AI 资料/其他文件/'.$f->id.'-'.Names::clean($f->origin_filename, '文件', 80), 'id' => (int) $f->id, 'bytes' => max(0, (int) $f->size), 'name' => (string) $f->origin_filename, 'from' => 'AI 资料']);
                $out->add('refs', 1);
                $out->add('found', 1);
            }
        }
        Fs::close($h);
    }

    public function estimate(Job $job): int
    {
        return (int) OssFile::query()->where('enterprise_id', $job->company)->sum('size');
    }

    /**
     * 取一卷要用的附件：pack/want.ndjson 里 {n, id}，取到 pack/in/<n>，结果写 pack/got.ndjson。
     *
     * @param  list<string>  $bases  附件不在本机时，去这些内部地址拿
     */
    public function fetch(Job $job, array $bases): void
    {
        Fs::mkdir($job->path('pack/in'));
        $h = Fs::open($job->path('pack/got.ndjson.tmp'), 'wb');
        foreach (Fs::lines($job->path('pack/want.ndjson')) as $w) {
            $job->tick();
            $f = OssFile::withTrashed()->where('enterprise_id', $job->company)->whereNull('purged_at')->find((int) $w['id']);
            $to = $job->path('pack/in/'.(int) $w['n']);
            $ok = $f !== null && ($this->local($f, $to, $job) || $this->remote($f, $to, $bases));
            Fs::line($h, ['n' => (int) $w['n'], 'ok' => $ok]);
        }
        Fs::close($h);
        if (! rename($job->path('pack/got.ndjson.tmp'), $job->path('pack/got.ndjson'))) {
            throw new RuntimeException('export: rename failed');
        }
    }

    /** @param list<array<string, mixed>> $want @param resource $h */
    private function check(Job $job, array $want, $h, Unit $out): void
    {
        if ($want === []) {
            return;
        }
        $ids = $keys = [];
        foreach ($want as $r) {
            $r['by'] === 'id' ? $ids[] = (int) $r['id'] : $keys[] = (string) $r['id'];
        }
        $have = static fn () => OssFile::withTrashed()->where('enterprise_id', $job->company)->whereNull('purged_at');
        $byId = $ids === [] ? collect() : $have()->whereIn('id', $ids)->get(['id', 'size', 'object_key'])->keyBy('id');
        $byKey = $keys === [] ? collect() : $have()->whereIn('object_key', $keys)->get(['id', 'size', 'object_key'])->keyBy('object_key');
        foreach ($want as $r) {
            $f = $r['by'] === 'id' ? $byId->get((int) $r['id']) : $byKey->get((string) $r['id']);
            if ($f === null) {
                $out->missing($r['path'], $r['name'], $r['from'], '没有找到这个文件');

                continue;
            }
            if (str_ends_with((string) $r['path'], '.*')) {   // 取数的那一步不知道是什么格式的图
                $ext = strtolower(pathinfo((string) $f->object_key, PATHINFO_EXTENSION));
                $r['path'] = substr((string) $r['path'], 0, -1).(preg_match('/^[a-z0-9]{1,8}$/', $ext) === 1 ? $ext : 'bin');
            }
            Fs::line($h, ['path' => $r['path'], 'id' => (int) $f->id, 'bytes' => max(0, (int) $f->size), 'name' => $r['name'], 'from' => $r['from']]);
            $out->add('found', 1);
        }
    }

    private function local(OssFile $f, string $to, Job $job): bool
    {
        $key = (string) $f->object_key;
        if ($key === '' || str_contains($key, '..') || config('filesystems.disks.'.$f->bucket) === null) {
            return false;
        }
        $disk = Storage::disk((string) $f->bucket);
        if (! $disk->exists($key) || ! is_resource($in = $disk->readStream($key))) {
            return false;
        }
        try {
            Fs::pump($in, $to, $job->tick(...));
        } finally {
            fclose($in);
        }

        return true;
    }

    /** 每个地址都明确说没有，才算没有；有一个问不到就报错重试，不能把「没连上」当成「文件丢了」 @param list<string> $bases */
    private function remote(OssFile $f, string $to, array $bases): bool
    {
        $key = (string) $f->object_key;
        if ($bases === [] || $key === '' || str_contains($key, '..')) {
            return false;
        }
        $public = $f->bucket === 'public';
        $path = $public ? '/storage/'.implode('/', array_map('rawurlencode', explode('/', $key))) : '/api/v1/oss/files/'.$f->id.'/raw';
        $unknown = false;
        foreach ($bases as $b) {
            $r = Http::connectTimeout(3)->timeout(600)->withoutRedirecting()->withHeaders($public ? [] : ['X-Oss-Raw-Token' => (string) config('oss.raw_token')])
                ->withOptions(['sink' => $to])->get(rtrim($b, '/').$path.($public ? self::signed($key) : ''));
            if ($r->status() === 200) {
                $len = $r->header('Content-Length');
                clearstatcache(true, $to);
                if ($len !== '' && $r->header('Content-Encoding') === '' && (int) $len !== filesize($to)) {
                    throw new RuntimeException('export: short download');
                }

                return true;
            }
            @unlink($to);
            $unknown = $unknown || $r->status() !== 404;
        }
        if ($unknown) {
            throw new RuntimeException('export: file service refused');
        }

        return false;
    }

    /** 附件访问控制（契约 78）上线后，直接取附件的网址要带签名；还没上线就不带。每次取之前现签，10 分钟有效 */
    private static function signed(string $key): string
    {
        $c = 'App\\Support\\Jdy2FileLink';

        return class_exists($c) && ($t = (string) $c::sign($key, time() + 600)) !== '' ? '?jt='.rawurlencode($t) : '';
    }
}
