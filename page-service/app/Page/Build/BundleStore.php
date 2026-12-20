<?php

namespace App\Page\Build;

use RuntimeException;

/**
 * 编译产物放在硬盘上：{bundle_dir}/{编号}/page.js、page.css，nginx 的 /pg/b/ 直接指到这个目录（带内容安全策略头）。
 * 编号是随机的 32 位十六进制，猜不出来；知道编号能拿到的只是页面的代码，数据不在里面（数据每次现取，要过权限）。
 */
class BundleStore
{
    /** @return array{key: string, digest: string, bytes: int} */
    public function put(string $js, string $css): array
    {
        $key = bin2hex(random_bytes(16));
        $dir = $this->dir($key);
        if (! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException('页面文件写不进去');
        }
        // 先写临时名再改名：nginx 不会读到写了一半的文件
        foreach (['page.js' => $js, 'page.css' => $css] as $name => $content) {
            $tmp = $dir.DIRECTORY_SEPARATOR.'.'.$name.'.tmp';
            if (file_put_contents($tmp, $content) === false || ! rename($tmp, $dir.DIRECTORY_SEPARATOR.$name)) {
                throw new RuntimeException('页面文件写不进去');
            }
            @chmod($dir.DIRECTORY_SEPARATOR.$name, 0644);
        }

        return ['key' => $key, 'digest' => hash('sha256', $js."\0".$css), 'bytes' => strlen($js) + strlen($css)];
    }

    public function exists(?string $key): bool
    {
        return $this->valid($key) && is_file($this->dir($key).DIRECTORY_SEPARATOR.'page.js');
    }

    public function delete(?string $key): void
    {
        if (! $this->valid($key)) {
            return;
        }
        $dir = $this->dir($key);
        foreach (['page.js', 'page.css', '.page.js.tmp', '.page.css.tmp'] as $name) {
            @unlink($dir.DIRECTORY_SEPARATOR.$name);
        }
        @rmdir($dir);
    }

    private function valid(?string $key): bool
    {
        return is_string($key) && preg_match('/^[a-f0-9]{32}$/', $key) === 1;
    }

    private function dir(string $key): string
    {
        return rtrim((string) config('page.bundle_dir'), '/\\').DIRECTORY_SEPARATOR.$key;
    }
}
