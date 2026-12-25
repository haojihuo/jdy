<?php

namespace App\Billing\Release\Export;

use App\Billing\Release\Day;
use App\Billing\Release\ReleaseCases;
use Illuminate\Support\Facades\DB;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\Stopped;
use RuntimeException;
use ZipArchive;

/**
 * 打包。每一卷都是完整的 zip，单独能解开。
 *
 * 第 1 卷放说明、清单、没有导出的、组织人员，数据从第 2 卷起，第 1 卷最后封（那时才知道一共几卷、每个文件在哪一卷）；
 * 全部加起来放得下一卷，就只有一卷。先写成 .part，重新打开逐个文件核对过，才改成正式名字并记下来；中断后从没封好的那一卷重做。
 */
class ExportPacker
{
    private const MAX_ENTRIES = 20000;

    /** 本来就压缩过的，不再压 */
    private const STORED = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'mp4', 'mov', 'mp3', 'm4a', 'zip', 'rar', '7z', 'gz', 'docx', 'xlsx', 'pptx'];

    private const SOURCES = ['forms', 'flows', 'designs', 'boards', 'qrcodes', 'qrimages', 'tables', 'survey', 'pages', 'docs', 'maps', 'site', 'aidocs', 'articles', 'hardsys', 'resolve'];

    public function __construct(private readonly ReleaseCases $cases) {}

    /**
     * @param  callable(list<string>): mixed  $fetch  让文件服务取这一卷要的附件
     * @param  callable(float): void  $progress
     * @return array<string, int>
     */
    public function pack(Job $job, object $e, string $company, callable $fetch, callable $progress): array
    {
        Fs::mkdir($job->path('pack'));
        Fs::mkdir($job->path('parts'));
        $s = Fs::json($job->path('pack/state.json')) ?? $this->plan($job);
        $limit = max(50, min(500, (int) config('release.export.part_mb'))) * 1048576;
        if (config('release.export.test_part_bytes') && app()->runningUnitTests()) {
            $limit = (int) config('release.export.test_part_bytes');
        }
        $single = $s['bytes'] + $s['entries'] * 300 + 1048576 <= $limit;

        while (! $single && $s['at'] < $s['entries']) {
            $job->tick();
            $this->space($limit);
            [$items, $offset] = $this->take($job, $s['offset'], $limit);
            $got = $this->seal($job, $e, $s['no'], $items, $fetch);
            $s = ['at' => $s['at'] + count($items), 'offset' => $offset, 'no' => $s['no'] + 1, 'files' => $s['files'] + $got['files'], 'lost' => $s['lost'] + $got['lost']] + $s;
            Fs::putJson($job->path('pack/state.json'), $s);
            $progress($s['at'] / $s['entries']);
        }

        $job->tick();
        $this->space($limit);
        $items = $single ? $this->take($job, 0, PHP_INT_MAX)[0] : [];
        $counts = $this->counts($job);
        $got = $this->seal($job, $e, 1, $items, $fetch, function (int $lost, int $files) use ($job, $e, $company, $s, $single, &$counts): array {
            $counts['missing'] = $s['known_missing'] + $s['lost'] + $lost;
            $counts['files'] = $s['files'] + $files + ($counts['files'] ?? 0);
            // 数量必须对得上：登记的附件 = 放进去的 + 列在「没有导出的」里的
            if (($counts['refs'] ?? 0) !== ($counts['found'] ?? 0) + ($counts['refs_missing'] ?? 0) || $s['files'] + $files + $s['lost'] + $lost !== ($counts['found'] ?? 0)) {
                throw new RuntimeException('export: file count mismatch');
            }

            return $this->front($job, $e, $company, $single ? 1 : $s['no'] - 1, $counts);
        });
        $have = DB::table('rel_export_parts')->where('export_id', $e->id)->orderBy('no')->pluck('no')->all();
        if (array_map('intval', $have) !== range(1, $single ? 1 : $s['no'] - 1)) {
            throw new RuntimeException('export: parts missing');
        }
        $progress(1.0);

        return ['forms' => $counts['forms'] ?? 0, 'records' => $counts['records'] ?? 0, 'files' => $counts['files'], 'missing' => $counts['missing']];
    }

    /** 定下所有文件的先后 @return array<string, int> */
    private function plan(Job $job): array
    {
        $out = Fs::open($job->path('pack/entries.ndjson'), 'wb');
        $lost = Fs::open($job->path('pack/missing-0.ndjson'), 'wb');
        $seen = [];
        $n = $bytes = $missing = 0;
        $once = static function (string $path) use (&$seen): void {
            $k = substr(md5(mb_strtolower($path), true), 0, 12);
            if (isset($seen[$k]) || ! Names::safe($path)) {
                throw new RuntimeException('export: duplicate or bad path');
            }
            $seen[$k] = true;
        };
        foreach (self::SOURCES as $step) {
            foreach (glob($job->path('work/'.$step).'/u-?????', GLOB_ONLYDIR) ?: [] as $u) {
                $rel = substr($u, strlen($job->dir) + 1);
                foreach (Fs::lines($u.'/files.ndjson') as $f) {
                    $once($f['path']);
                    Fs::line($out, ['path' => $f['path'], 'src' => $rel.'/'.basename($f['src']), 'bytes' => (int) $f['bytes']]);
                    $n++;
                    $bytes += (int) $f['bytes'];
                }
                foreach ($step === 'resolve' ? Fs::lines($u.'/found.ndjson') : [] as $f) {
                    $once($f['path']);
                    Fs::line($out, ['path' => $f['path'], 'id' => (int) $f['id'], 'bytes' => (int) $f['bytes'], 'name' => $f['name'], 'from' => $f['from']]);
                    $n++;
                    $bytes += (int) $f['bytes'];
                }
                foreach (Fs::lines($u.'/missing.ndjson') as $m) {
                    Fs::line($lost, $m);
                    $missing++;
                }
            }
        }
        foreach (Fs::lines($job->path('work/org/u-00001/files.ndjson')) as $f) {
            $bytes += (int) $f['bytes'];
        }
        Fs::close($out);
        Fs::close($lost);
        $s = ['entries' => $n, 'bytes' => $bytes, 'known_missing' => $missing, 'at' => 0, 'offset' => 0, 'no' => 2, 'files' => 0, 'lost' => 0];
        Fs::putJson($job->path('pack/state.json'), $s);

        return $s;
    }

    /** 从上次停的地方取够一卷；单个文件超过一卷的自己占一卷 @return array{list<array<string, mixed>>, int} */
    private function take(Job $job, int $offset, int $limit): array
    {
        $h = Fs::open($job->path('pack/entries.ndjson'), 'rb');
        fseek($h, $offset);
        $items = [];
        $sum = 0;
        while (($line = fgets($h)) !== false) {
            $f = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
            $sum += $f['bytes'] + 300;
            if ($items !== [] && $limit !== PHP_INT_MAX && ($sum > $limit || count($items) >= self::MAX_ENTRIES)) {
                break;
            }
            $items[] = $f;
            $offset = ftell($h);
        }
        fclose($h);

        return [$items, $offset];
    }

    /**
     * 封一卷。
     *
     * @param  list<array<string, mixed>>  $items
     * @param  null|callable(int, int): list<array{path: string, file: string}>  $front  第 1 卷另加的几个文件，要等别的都定了才写
     * @return array{files: int, lost: int}
     */
    private function seal(Job $job, object $e, int $no, array $items, callable $fetch, ?callable $front = null): array
    {
        Fs::remove($job->path('pack/in'));
        $want = array_filter($items, static fn (array $f): bool => isset($f['id']));
        $ok = [];
        if ($want !== []) {
            $h = Fs::open($job->path('pack/want.ndjson'), 'wb');
            foreach ($want as $i => $f) {
                Fs::line($h, ['n' => $i, 'id' => $f['id']]);
            }
            Fs::close($h);
            @unlink($job->path('pack/got.ndjson'));
            $fetch(array_map(static fn (string $u): string => '--base='.$u, (array) config('release.export.oss_urls')));
            foreach (Fs::lines($job->path('pack/got.ndjson')) as $g) {
                $ok[(int) $g['n']] = $g['ok'] === true;
            }
            if (count($ok) !== count($want)) {
                throw new RuntimeException('export: fetch incomplete');
            }
        }

        $lost = Fs::open($job->path('pack/missing-'.$no.'.ndjson'), 'wb');
        $list = Fs::open($job->path('pack/list-'.$no.'.ndjson'), 'wb');
        $put = $hash = [];
        $files = $gone = 0;
        $add = static function (string $path, string $file) use (&$put, &$hash, $list, $no, $job): void {
            $job->tick();
            // 只收这次导出自己目录里的普通文件
            if (is_link($file) || ! is_file($file) || ! str_starts_with((string) realpath($file), $job->dir.'/')) {
                throw new RuntimeException('export: bad source');
            }
            $put[$path] = $file;
            $hash[$path] = hash_file('sha256', $file);
            Fs::line($list, ['path' => $path, 'bytes' => filesize($file), 'sha256' => $hash[$path], 'no' => $no]);
        };
        foreach ($items as $i => $f) {
            if (! isset($f['id'])) {
                $add($f['path'], $job->path($f['src']));
            } elseif ($ok[$i]) {
                $add($f['path'], $job->path('pack/in/'.$i));
                $files++;
            } else {
                Fs::line($lost, ['path' => $f['path'], 'name' => $f['name'], 'from' => $f['from'], 'why' => '文件已经不在服务器上']);
                $gone++;
            }
        }
        Fs::close($lost);
        if ($front !== null) {
            foreach (Fs::lines($job->path('work/org/u-00001/files.ndjson')) as $f) {
                $add($f['path'], $job->path('work/org/u-00001/'.basename($f['src'])));
            }
            fflush($list);
            foreach ($front($gone, $files) as $f) {
                $put[$f['path']] = $f['file'];
                $hash[$f['path']] = hash_file('sha256', $f['file']);
            }
        }
        Fs::close($list);

        $rel = 'parts/'.$no.'.zip';
        $file = $job->path($rel);
        $this->zip($file.'.part', $put);
        $this->verify($job, $file.'.part', $hash);
        [$bytes, $sha, $chunks] = $this->sums($file.'.part');
        if (! rename($file.'.part', $file)) {
            throw new RuntimeException('export: rename failed');
        }
        DB::table('rel_export_parts')->updateOrInsert(['export_id' => $e->id, 'no' => $no], ['path' => $rel, 'bytes' => $bytes, 'sha256' => $sha, 'chunks' => json_encode($chunks)]);
        Fs::remove($job->path('pack/in'));

        return ['files' => $files, 'lost' => $gone];
    }

    /** @param array<string, string> $put 包内路径 => 文件 */
    private function zip(string $to, array $put): void
    {
        @unlink($to);
        $z = new ZipArchive;
        if ($z->open($to, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
            throw new RuntimeException('export: zip open failed');
        }
        foreach ($put as $path => $file) {
            $path = (string) $path;
            if (! $z->addFile($file, $path, 0, 0, ZipArchive::FL_ENC_UTF_8)) {
                throw new RuntimeException('export: zip add failed');
            }
            if (in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::STORED, true)) {
                $z->setCompressionName($path, ZipArchive::CM_STORE);
            }
        }
        if (! $z->close()) {
            throw new RuntimeException('export: zip close failed');
        }
    }

    /** 重新打开，逐个文件解出来和原文件比 @param array<string, string> $hash */
    private function verify(Job $job, string $file, array $hash): void
    {
        $z = new ZipArchive;
        if ($z->open($file, ZipArchive::CHECKCONS | ZipArchive::RDONLY) !== true || $z->numFiles !== count($hash)) {
            throw new RuntimeException('export: zip verify failed');
        }
        foreach ($hash as $path => $want) {
            $job->tick();
            $in = $z->getStream((string) $path);
            $c = hash_init('sha256');
            if ($in === false) {
                throw new RuntimeException('export: zip verify failed');
            }
            hash_update_stream($c, $in);
            fclose($in);
            if (! hash_equals($want, hash_final($c))) {
                throw new RuntimeException('export: zip verify failed');
            }
        }
        $z->close();
    }

    /** @return array{int, string, list<string>} 大小、整卷校验值、每 8 MB 一个 */
    private function sums(string $file): array
    {
        $h = Fs::open($file, 'rb');
        $all = hash_init('sha256');
        $chunks = [];
        $n = 0;
        while (! feof($h)) {
            $one = hash_init('sha256');
            $got = 0;
            while ($got < Exports::CHUNK && ! feof($h)) {
                $buf = fread($h, 1048576);
                if ($buf === false) {
                    throw new RuntimeException('export: read failed');
                }
                hash_update($one, $buf);
                hash_update($all, $buf);
                $got += strlen($buf);
            }
            if ($got > 0) {
                $chunks[] = hash_final($one);
                $n += $got;
            }
        }
        fclose($h);

        return [$n, hash_final($all), $chunks];
    }

    /** 各步的数加起来 @return array<string, int> */
    private function counts(Job $job): array
    {
        $sum = [];
        foreach (['org', ...self::SOURCES] as $step) {
            foreach (glob($job->path('work/'.$step).'/u-?????/stats.json') ?: [] as $f) {
                foreach (Fs::json($f) as $k => $n) {
                    // 附件「没找到」单独数，用来对数
                    $k = $step === 'resolve' && $k === 'missing' ? 'refs_missing' : $k;
                    $sum[$k] = ($sum[$k] ?? 0) + $n;
                }
            }
        }

        return $sum;
    }

    /** @param array<string, int> $n @return list<array{path: string, file: string}> */
    private function front(Job $job, object $e, string $company, int $parts, array $n): array
    {
        $dir = $job->path('pack');
        $csv = static function (string $name, array $head, string $glob, callable $row) use ($dir): string {
            $h = Fs::open($dir.'/'.$name, 'wb');
            $cell = static fn (mixed $v): string => '"'.str_replace('"', '""', preg_match('/^[=+\-@\t\r]/', (string) $v) === 1 ? "'".$v : (string) $v).'"';
            Fs::write($h, "\xEF\xBB\xBF".implode(',', array_map($cell, $head))."\r\n");
            $files = glob($dir.'/'.$glob) ?: [];
            natsort($files);
            foreach ($files as $f) {
                foreach (Fs::lines($f) as $r) {
                    Fs::write($h, implode(',', array_map($cell, $row($r)))."\r\n");
                }
            }
            Fs::close($h);

            return $dir.'/'.$name;
        };
        $out = [
            ['path' => '清单.csv', 'file' => $csv('list.csv', ['文件', '大小（字节）', 'SHA256 校验值', '在第几卷'], 'list-*.ndjson', static fn (array $r): array => [$r['path'], $r['bytes'], $r['sha256'], $r['no']])],
            ['path' => '没有导出的.csv', 'file' => $csv('missing.csv', ['在哪里用到', '文件名', '原来应放在', '原因'], 'missing-*.ndjson', static fn (array $r): array => [$r['from'], $r['name'], $r['path'], $r['why']])],
        ];
        $per = '';
        foreach (['forms', 'flows', 'designs', 'boards', 'qrcodes', 'tables', 'survey', 'articles', 'hardsys'] as $step) {
            foreach (glob($job->path('work/'.$step).'/u-?????/counts.ndjson') ?: [] as $f) {
                foreach (Fs::lines($f) as $r) {
                    $per .= '  '.$r['kind'].'  '.Names::clean($r['name'], '（没有名字）', 80).'：'.$r['n']." 条\r\n";
                }
            }
        }
        $c = $this->cases->current((int) $e->company_id);
        $when = match ($c?->status) {
            'KEPT' => '企业已停用，数据保留到 '.substr((string) $c->keep_until, 0, 10).'，之后可能被清除。清除前会提前通知，续费就能恢复使用。',
            'BUFFER' => '套餐已到期，还在缓冲期。缓冲期结束会先停用（数据不动），再保留一段时间后才会清除，具体日期看「费用中心」。',
            default => '导出时套餐还没有到期。到期后先是缓冲期，再停用，再保留一段时间后才会清除，具体日期看「费用中心」。',
        };
        $g = static fn (string $k): int => $n[$k] ?? 0;
        $text = Excludes::text(Excludes::of(DB::table('rel_exports')->find($e->id)) ?? Excludes::now())."\r\n"
            .Limits::text($n)
            .'企业：'.($company !== '' ? $company : '编号 '.$e->company_id)."\r\n"
            .'数据截止：'.Day::at('@'.$job->cutoff)->format('Y-m-d H:i:s')."（北京时间）\r\n"
            .'一共：'.$parts." 卷\r\n\r\n"
            ."怎么解开\r\n  每一卷都是单独的 zip，直接解压就行，不用别的工具。多卷时解压到同一个文件夹，目录会自动合在一起。\r\n"
            ."  Windows 请先把 zip 放在路径短的地方（例如 D:\\导出）再解压，避免路径太长。\r\n"
            ."  表格用 Excel 或 WPS 打开；ndjson 是原始数据，一行一条，给技术人员导入别的系统用。\r\n\r\n"
            ."有多少\r\n  系统 {$g('systems')} 个，表单 {$g('forms')} 张，单据 {$g('records')} 条，子表明细 {$g('lines')} 行，审批单 {$g('approvals')} 张\r\n"
            ."  问卷 {$g('surveys')} 份，答卷 {$g('responses')} 份，页面 {$g('pages')} 个，在线文档 {$g('docs')} 份，员工 {$g('people')} 人\r\n"
            ."  看板 {$g('boards')} 个，流程设计 {$g('designs')} 版，二维码 {$g('qrcodes')} 个，数据流结果表 {$g('tables')} 张（{$g('tablerows')} 行）\r\n"
            ."  官网 {$g('sites')} 个（{$g('sitepages')} 页），平面图 {$g('plans')} 张，地图正式版 {$g('snapshots')} 份，AI 报告 {$g('aireports')} 份，AI 专家资料 {$g('aidocs')} 篇，公众号文章 {$g('articles')} 篇，AI 写程序做的系统 {$g('hardsystems')} 个\r\n"
            ."  附件 {$g('files')} 个；没有导出的 {$g('missing')} 个，逐个写在「没有导出的.csv」里\r\n\r\n"
            ."表单附件列、签名列写的是包里的位置，从解压后的文件夹开始找。\r\n单据编号就是系统里数据列表显示的编号；M 开头的是系统里没有编号的老单据。\r\n\r\n"
            ."没有放进来的\r\n  最上面写的那些；已删除的单据、已删除的系统；密码、登录凭证和各种密钥。\r\n"
            ."  开始导出之后才新增的内容；导出途中改动的，以取到时的内容为准。\r\n\r\n"
            .'数据什么时候清除：'.$when."\r\n\r\n每一类的条数\r\n".$per;
        $f = $dir.'/readme.txt';
        $h = Fs::open($f, 'wb');
        Fs::write($h, "\xEF\xBB\xBF".$text);
        Fs::close($h);
        array_unshift($out, ['path' => '先看这里.txt', 'file' => $f]);

        return $out;
    }

    /** 做的途中别人把盘写满了，也要停下来，不能拖垮别的程序 */
    protected function space(int $limit): void
    {
        $free = @disk_free_space(Exports::root());
        if ($free === false || $free < $limit * 2 + config('release.export.min_free_gb') * 1024 ** 3 / 2) {
            throw new Stopped('space');
        }
    }
}
