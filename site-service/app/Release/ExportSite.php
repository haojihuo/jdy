<?php

namespace App\Release;

use App\Site\Models\Site;
use App\Site\Models\SiteAsset;
use App\Site\Models\SiteVersion;
use App\Site\Publish\PublishFs;
use App\Site\Publish\StaticBuilder;
use App\Site\SiteService;
use Jdy2\Release\Export\Fs;
use Jdy2\Release\Export\Job;
use Jdy2\Release\Export\Names;
use Jdy2\Release\Export\OwnFile;
use Jdy2\Release\Export\Secrets;
use Jdy2\Release\Export\Unit;
use Jdy2\Release\Export\Workbook;
use Throwable;

/**
 * 官网：正在用的那一版做成不联网也能打开的网页；没有发布过的，照草稿现生成一份。另带草稿和每一版的内容、全部图片素材。
 * 网页是照发布目录抄的，只改链接：线上「./news/」这样的地址，在自己电脑上打开会变成一个文件夹，要写到 index.html。
 */
class ExportSite
{
    private const ROOT = '官网/网页/';

    private const STATUS = ['draft' => '草稿，没有发布过', 'published' => '已发布', 'unpublished' => '已下线'];

    private const VERSION = ['building' => '生成中', 'failed' => '没做成', 'pending_review' => '审核中', 'rejected' => '审核没过', 'published' => '发布过', 'live' => '正在用', 'archived' => '以前的'];

    public function __construct(private readonly PublishFs $fs, private readonly StaticBuilder $builder, private readonly SiteService $sites) {}

    public function run(Job $job): void
    {
        $job->each('site', static fn (): array => Site::query()->where('company_id', $job->company)->orderBy('id')->get(['id'])->map(static fn (Site $s): array => ['id' => (int) $s->id])->values()->all(),
            fn (array $u, Unit $out) => $this->one($job, Site::query()->where('company_id', $job->company)->findOrFail($u['id']), $out));
    }

    public function estimate(Job $job): int
    {
        $n = (int) SiteAsset::query()->where('company_id', $job->company)->sum('bytes');
        foreach (Site::query()->where('company_id', $job->company)->pluck('id') as $id) {
            $n += (int) SiteVersion::query()->where('site_id', $id)->max('bytes');
        }

        return $n * 2;
    }

    private function one(Job $job, Site $site, Unit $out): void
    {
        $live = $this->fs->currentVersionDir((int) $site->id);
        $live = $live === null ? false : realpath($live);
        $home = realpath($this->fs->siteDir((int) $site->id));
        $draft = null;
        if ($live === false || $home === false || ! str_starts_with($live, $home.'/v')) {
            $live = $draft = $this->draft($site, $out);
        }
        $need = ['media' => [], 'library' => [], 'files' => []];
        $pages = 0;
        if ($live !== null) {
            foreach ($this->files($live) as $rel) {
                $job->tick();
                if (in_array($rel, ['robots.txt', 'sitemap.xml'], true)) {
                    continue;   // 只对搜索引擎有用
                }
                $to = self::ROOT.$rel;
                if (! Names::safe($to)) {
                    $out->missing('官网/网页', $rel, '官网', '文件名不能用');

                    continue;
                }
                if (preg_match('/\.(html|css)$/', $rel, $m) !== 1) {
                    $this->copy($job, $live.'/'.$rel, $out->file($to));

                    continue;
                }
                $pre = str_repeat('../', substr_count($rel, '/')) ?: './';
                $h = Fs::open($out->file($to), 'wb');
                Fs::write($h, $this->offline((string) file_get_contents($live.'/'.$rel), $m[1] === 'html', $pre, $job->company, $need));
                Fs::close($h);
                $pages += $m[1] === 'html' ? 1 : 0;
            }
        }
        if ($draft !== null) {
            Fs::remove($draft);
        }
        $this->media($job, $site, $out, $need['media']);
        foreach (array_keys($need['library']) as $name) {
            $from = $this->fs->root().'/_library/'.$name;
            is_file($from) && ! is_link($from) ? $this->copy($job, $from, $out->file(self::ROOT.'_library/'.$name)) : $out->missing(self::ROOT.'_library/'.$name, $name, '官网', '图片找不到了');
        }
        foreach ($need['files'] as $key => $name) {
            $out->attach(self::ROOT.'_files/'.$name, 'key', (string) $key, basename((string) $key), '官网');
        }
        $this->content($job, $site, $out, $draft !== null, $pages);
        $out->add('sites', 1);
        $out->add('sitepages', $pages);
    }

    /** 没有发布过的：照草稿生成一份，放在这次导出自己的目录里，不碰发布目录 */
    private function draft(Site $site, Unit $out): ?string
    {
        $dir = $out->sharedPath('draft');
        Fs::mkdir($dir);
        try {
            $this->builder->buildAll($site, $this->sites->config($site), $dir);

            return $dir;
        } catch (Throwable) {
            Fs::remove($dir);
            $out->missing('官网/网页/index.html', '官网网页', '官网', '还没有发布过，草稿现在也生成不了网页；文字和图片都在「官网」文件夹里');

            return null;
        }
    }

    /** 目录里的普通文件，不跟着软链接走 @return list<string> */
    private function files(string $dir, string $rel = ''): array
    {
        $out = [];
        foreach (scandir($dir.'/'.$rel) ?: [] as $f) {
            $p = $dir.'/'.$rel.$f;
            if ($f[0] === '.' || is_link($p)) {
                continue;
            }
            is_dir($p) ? array_push($out, ...$this->files($dir, $rel.$f.'/')) : $out[] = $rel.$f;
        }

        return $out;
    }

    /** @param array{media: array<string, true>, library: array<string, true>, files: array<string, string>} $need */
    private function offline(string $s, bool $html, string $pre, int $company, array &$need): string
    {
        $map = static function (string $u) use ($pre, $company, &$need): string {
            if (preg_match('#^/site-library/([a-z0-9][a-z0-9.-]{1,100})$#', $u, $m) === 1 && ! str_contains($m[1], '..')) {
                $need['library'][$m[1]] = true;

                return $pre.'_library/'.$m[1];
            }
            if (($key = OwnFile::key($u, $company)) !== null) {
                $need['files'][$key] ??= (count($need['files']) + 1).'-'.Names::clean(basename($key), '图片', 60);

                return $pre.'_files/'.rawurlencode($need['files'][$key]);
            }
            if (preg_match('#^(\.{1,2}/[^?\#]*)(\?[^\#]*)?(\#.*)?$#', $u, $m) !== 1) {
                return $u;
            }
            if (preg_match('#(?:^|/)_media/([^/]+)$#', $m[1], $f) === 1) {
                $need['media'][rawurldecode($f[1])] = true;
            }

            return $m[1].(str_ends_with($m[1], '/') ? 'index.html' : '').($m[3] ?? '');
        };
        $esc = static fn (string $u): string => htmlspecialchars($u, ENT_QUOTES);
        if ($html) {
            $s = (string) preg_replace_callback('/(\s(?:href|src|poster|data-src)\s*=\s*)(["\'])(.*?)\2/is', static fn (array $m): string => $m[1].'"'.$esc($map(html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5))).'"', $s);
            $s = (string) preg_replace_callback('/(\ssrcset\s*=\s*)(["\'])(.*?)\2/is', static fn (array $m): string => $m[1].'"'.$esc(implode(', ', array_map(static function (string $x) use ($map): string {
                [$u, $w] = explode(' ', trim($x), 2) + [1 => ''];

                return trim($map($u).' '.$w);
            }, explode(',', html_entity_decode($m[3], ENT_QUOTES | ENT_HTML5))))).'"', $s);
        }

        // 样式里的图片：url(...)，写在标签里的引号可能是转义过的
        return (string) preg_replace_callback('/url\(\s*((?:"|\'|&quot;|&\#0?39;)?)([^)"\'&\s]+)((?:"|\'|&quot;|&\#0?39;)?)\s*\)/i', static fn (array $m): string => 'url('.$m[1].$map($m[2]).$m[3].')', $s);
    }

    /** 全部图片素材（没删的，加上网页里用到的） @param array<string, true> $used */
    private function media(Job $job, Site $site, Unit $out, array $used): void
    {
        foreach (SiteAsset::query()->where('company_id', $job->company)->where('site_id', $site->id)->orderBy('id')->get() as $a) {
            foreach ([$a->path, ...array_values((array) $a->variants)] as $p) {
                $used[basename((string) $p)] = true;
            }
        }
        foreach (array_keys($used) as $name) {
            $name = (string) $name;
            $from = $this->fs->mediaDir((int) $site->id).'/'.$name;
            $to = self::ROOT.'_media/'.$name;
            if (! Names::safe($to) || str_contains($name, '/') || is_link($from) || ! is_file($from)) {
                $out->missing(Names::safe($to) ? $to : '官网/网页/_media', $name, '官网图片', '图片找不到了');

                continue;
            }
            $this->copy($job, $from, $out->file($to));
            $out->add('sitefiles', 1);
        }
    }

    private function content(Job $job, Site $site, Unit $out, bool $draft, int $pages): void
    {
        $tz = (string) config('app.timezone');
        $wb = new Workbook($out->file('官网/官网资料.xlsx'));
        $wb->sheet('官网', ['网址名', '状态', '最近发布', '网页是哪一版']);
        $wb->row(0, [$site->slug, self::STATUS[$site->status] ?? $site->status, Job::time($site->getRawOriginal('published_at'), $tz), $pages === 0 ? '没有网页' : ($draft ? '草稿（没有发布过）' : '正在用的一版')]);
        $wb->sheet('发布记录', ['第几版', '状态', '说明', '什么时候发布的', '内容放在哪']);
        Fs::putJson($out->file('官网/内容/草稿.json'), Secrets::strip($this->sites->config($site)));
        foreach (SiteVersion::query()->where('site_id', $site->id)->orderBy('version')->pluck('id') as $id) {
            $job->tick();
            $v = SiteVersion::query()->findOrFail($id);
            $f = '官网/内容/第'.$v->version.'版.json';
            $wb->row(1, [(int) $v->version, (int) $site->published_version_id === (int) $v->id ? '正在用' : (self::VERSION[$v->status] ?? $v->status), $v->note, Job::time($v->getRawOriginal('published_at'), $tz), $f]);
            Fs::putJson($out->file($f), Secrets::strip($v->siteConfig()));
        }
        $wb->sheet('图片', ['名字', '文件', '宽', '高']);
        foreach (SiteAsset::query()->where('company_id', $job->company)->where('site_id', $site->id)->orderBy('id')->get() as $a) {
            $wb->row(2, [$a->name, self::ROOT.'_media/'.basename((string) $a->path), $a->width, $a->height]);
        }
        $wb->close();
        $h = Fs::open($out->file('官网/怎么看.txt'), 'wb');
        Fs::write($h, "\xEF\xBB\xBF打开「网页」文件夹里的 index.html 就能看，不用联网。\r\n多卷时先把每一卷都解压到同一个文件夹，不然图片可能不显示。\r\n留言、搜索和「加载更多」要联网才能用，在这里点了没有反应；留言已经在你们的表单数据里。\r\n「内容」文件夹里是每一版的文字和设置，给技术人员用。\r\n");
        Fs::close($h);
    }

    private function copy(Job $job, string $from, string $to): void
    {
        $in = Fs::open($from, 'rb');
        try {
            Fs::pump($in, $to, $job->tick(...));
        } finally {
            fclose($in);
        }
    }
}
