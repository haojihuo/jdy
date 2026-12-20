<?php

namespace App\Site\Publish;

use App\Site\Support\SiteException;
use Illuminate\Support\Facades\Log;

/**
 * 发布根目录的文件操作（H6）。布局：
 *   <root>/<site_id>/v<n>/…      每个发布版本一份静态文件（只写一次；内容重渲只换页面文件）
 *   <root>/<site_id>/current     → v<n>（软链，切换 = 上线 / 回滚）
 *   <root>/<site_id>/media/      上传素材（跨版本共享；每个版本里 _media → ../media）
 *   <root>/_live/<slug>          → ../<site_id>/current（只有「公开可见」的站点有；nginx 只从 _live 出文件）
 * 软链都用「先建临时链再 rename」原子替换；所有路径由数字 id 和校验过的 slug 拼成，不接受外部路径。
 */
class PublishFs
{
    public function root(): string
    {
        return rtrim((string) config('site.publish_root'), '/');
    }

    public function siteDir(int $siteId): string
    {
        return $this->root().'/'.$siteId;
    }

    public function versionDir(int $siteId, int $version): string
    {
        return $this->siteDir($siteId).'/v'.$version;
    }

    public function mediaDir(int $siteId): string
    {
        return $this->siteDir($siteId).'/media';
    }

    public function liveDir(): string
    {
        return $this->root().'/_live';
    }

    public function ensureRoot(): void
    {
        foreach ([$this->root(), $this->liveDir()] as $d) {
            if (! is_dir($d) && ! @mkdir($d, 0755, true) && ! is_dir($d)) {
                throw new SiteException(500, 'SITE_FS_ERROR', '发布目录不可写');
            }
        }
    }

    /** 新建一个临时构建目录（同一文件系统，便于 rename） */
    public function buildDir(int $siteId, int $version): string
    {
        $this->ensureRoot();
        $site = $this->siteDir($siteId);
        if (! is_dir($site.'/media') && ! @mkdir($site.'/media', 0755, true) && ! is_dir($site.'/media')) {
            throw new SiteException(500, 'SITE_FS_ERROR', '发布目录不可写');
        }
        $tmp = $site.'/.build-v'.$version.'-'.bin2hex(random_bytes(4));
        if (! @mkdir($tmp, 0755)) {
            throw new SiteException(500, 'SITE_FS_ERROR', '发布目录不可写');
        }

        return $tmp;
    }

    /** 写一个文件（原子：先写临时文件再 rename）；$rel 只能是构建器自己拼的相对路径 */
    public function write(string $dir, string $rel, string $content): int
    {
        $rel = ltrim($rel, '/');
        if ($rel === '' || str_contains($rel, '..') || str_contains($rel, "\0") || str_contains($rel, '\\')) {
            throw new SiteException(500, 'SITE_FS_ERROR', '非法的文件路径');
        }
        $path = $dir.'/'.$rel;
        $parent = dirname($path);
        if (! is_dir($parent) && ! @mkdir($parent, 0755, true) && ! is_dir($parent)) {
            throw new SiteException(500, 'SITE_FS_ERROR', '发布目录不可写');
        }
        $tmp = $parent.'/.tmp-'.bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $content) === false) {
            throw new SiteException(500, 'SITE_FS_ERROR', '写文件失败');
        }
        @chmod($tmp, 0644);
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new SiteException(500, 'SITE_FS_ERROR', '写文件失败');
        }

        return strlen($content);
    }

    public function copy(string $dir, string $rel, string $from): int
    {
        return $this->write($dir, $rel, (string) file_get_contents($from));
    }

    /** 原子替换软链：$link → $target（$target 写相对路径） */
    public function symlink(string $target, string $link): void
    {
        $tmp = dirname($link).'/.lnk-'.bin2hex(random_bytes(6));
        if (! @symlink($target, $tmp)) {
            throw new SiteException(500, 'SITE_FS_ERROR', '切换版本失败');
        }
        if (! @rename($tmp, $link)) {
            @unlink($tmp);
            throw new SiteException(500, 'SITE_FS_ERROR', '切换版本失败');
        }
    }

    public function finishBuild(string $tmp, int $siteId, int $version): string
    {
        $final = $this->versionDir($siteId, $version);
        if (file_exists($final)) {
            $this->remove($final);
        }
        // _media → ../media（素材跨版本共享）
        @symlink('../media', $tmp.'/_media');
        if (! @rename($tmp, $final)) {
            $this->remove($tmp);
            throw new SiteException(500, 'SITE_FS_ERROR', '发布目录不可写');
        }

        return $final;
    }

    public function setCurrent(int $siteId, int $version): void
    {
        if (! is_dir($this->versionDir($siteId, $version))) {
            throw new SiteException(409, 'SITE_VERSION_GONE', '这个版本的文件已清理，不能切换');
        }
        $this->symlink('v'.$version, $this->siteDir($siteId).'/current');
    }

    public function currentVersionDir(int $siteId): ?string
    {
        $cur = $this->siteDir($siteId).'/current';
        $real = is_link($cur) ? realpath($cur) : false;

        return $real !== false && is_dir($real) ? $real : null;
    }

    public function link(string $slug, int $siteId): void
    {
        self::assertSlug($slug);
        $this->ensureRoot();
        $this->symlink('../'.$siteId.'/current', $this->liveDir().'/'.$slug);
    }

    public function unlink(string $slug): void
    {
        self::assertSlug($slug);
        $l = $this->liveDir().'/'.$slug;
        if (is_link($l) || file_exists($l)) {
            if (! @unlink($l)) {
                Log::error('site.fs.unlink_failed', ['slug' => $slug]);
                throw new SiteException(500, 'SITE_FS_ERROR', '下线失败（软链删不掉）');
            }
        }
    }

    public function isLinked(string $slug): bool
    {
        return preg_match('/^[a-z0-9-]{3,32}$/', $slug) === 1 && is_link($this->liveDir().'/'.$slug);
    }

    /** 删目录（只删发布根以内的） */
    public function remove(string $path): void
    {
        $root = realpath($this->root());
        $real = is_link($path) ? $path : realpath($path);
        if ($root === false || $real === false || ! str_starts_with($real, $root.DIRECTORY_SEPARATOR) || $real === $root.'/_live') {
            return;
        }
        if (is_link($real) || is_file($real)) {
            @unlink($real);

            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            $f->isDir() && ! $f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($real);
    }

    public static function assertSlug(string $slug): void
    {
        if (preg_match('/^[a-z0-9-]{3,32}$/', $slug) !== 1) {
            throw new SiteException(500, 'SITE_FS_ERROR', '非法的 slug');
        }
    }
}
