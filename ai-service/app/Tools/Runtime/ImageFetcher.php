<?php

namespace App\Tools\Runtime;

/**
 * 把表单里的图片值（URL / data: / 本地相对路径）取成 base64，供视觉模型与 OCR 使用。
 *
 * 白名单域名（本站、OSS、配置里额外给的）之外只允许公网地址，拒绝内网；规则在 SafeHttpFetcher。限制大小与张数。
 */
class ImageFetcher
{
    private const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp'];

    /**
     * @return array{mime: string, base64: string, bytes: int, source: string}
     */
    public function fetch(string $source): array
    {
        $source = trim($source);
        if ($source === '') {
            throw ToolException::badRequest('图片地址为空');
        }

        if (str_starts_with($source, 'data:')) {
            return $this->fromDataUrl($source);
        }

        $maxBytes = max(1, (int) config('tools.image.max_mb', 10)) * 1024 * 1024;

        // 相对路径 / 本站绝对地址：优先直接读本地上传目录（不经 CDN 绕回自己），否则拼到本站地址走 HTTP
        $local = $this->readLocal($source);
        if ($local !== null) {
            return $this->fromBinary($local, $source, $maxBytes);
        }
        if (str_starts_with($source, '/')) {
            $base = rtrim((string) config('tools.image.public_base', ''), '/');
            if ($base === '') {
                throw ToolException::badRequest('图片是相对地址但未配置站点地址（JDY2_PUBLIC_BASE）');
            }
            $source = $base.$source;
        }

        // 校验、固定解析结果、逐跳跟重定向都在 SafeHttpFetcher 里（审计 Z-046）
        $response = app(SafeHttpFetcher::class)->get($source, (int) config('tools.image.timeout', 20), '图片', $maxBytes);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw ToolException::badRequest('下载图片失败（HTTP '.$response['status'].'）：'.$this->shortUrl($source));
        }

        return $this->fromBinary($response['body'], $source, $maxBytes, $response['content_type']);
    }

    /**
     * 相对路径（/storage/x.png）或本站 / OSS 域名下的绝对地址，若配置了 AI_TOOL_LOCAL_PUBLIC_ROOT 就直接读磁盘。
     * 返回 null 表示不是本地可读的地址，调用方继续走 HTTP。
     */
    private function readLocal(string $source): ?string
    {
        $root = rtrim((string) config('tools.image.local_public_root', ''), '/\\');
        if ($root === '') {
            return null;
        }
        $parts = parse_url($source);
        if ($parts === false) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host !== '' && ! in_array($host, $this->ownHosts(), true)) {
            return null;
        }
        $rel = rawurldecode(ltrim((string) ($parts['path'] ?? ''), '/'));
        // 防穿越：按段检查，不用 realpath 比前缀（上传目录 public/storage 是指向 storage/app/public 的 symlink，realpath 会跳出 root）
        if ($rel === '' || str_contains($rel, "\0") || in_array('..', explode('/', str_replace('\\', '/', $rel)), true)) {
            return null;
        }
        $path = $root.'/'.$rel;
        if (! is_file($path)) {
            return null;
        }

        return (string) file_get_contents($path);
    }

    /** 本站 / OSS 的域名（小写） */
    private function ownHosts(): array
    {
        $hosts = [];
        foreach (['tools.image.public_base', 'tools.image.oss_public_url'] as $key) {
            $h = parse_url((string) config($key, ''), PHP_URL_HOST);
            if (is_string($h) && $h !== '') {
                $hosts[] = strtolower($h);
            }
        }

        return array_values(array_unique($hosts));
    }

    /** @return array{mime: string, base64: string, bytes: int, source: string} */
    private function fromDataUrl(string $url): array
    {
        if (preg_match('#^data:(image/[a-z0-9.+-]+);base64,(.+)$#is', $url, $m) !== 1) {
            throw ToolException::badRequest('图片 data URL 格式不正确');
        }
        $mime = strtolower($m[1]);
        $bin = base64_decode($m[2], true);
        if ($bin === false) {
            throw ToolException::badRequest('图片 data URL 无法解码');
        }

        return $this->fromBinary($bin, 'data:', max(1, (int) config('tools.image.max_mb', 10)) * 1024 * 1024, $mime);
    }

    /** @return array{mime: string, base64: string, bytes: int, source: string} */
    private function fromBinary(string $bin, string $source, int $maxBytes, ?string $hintMime = null): array
    {
        $bytes = strlen($bin);
        if ($bytes === 0) {
            throw ToolException::badRequest('图片内容为空：'.$this->shortUrl($source));
        }
        if ($bytes > $maxBytes) {
            throw ToolException::badRequest(sprintf('图片超过 %d MB 上限：%s', (int) ($maxBytes / 1024 / 1024), $this->shortUrl($source)));
        }

        $mime = $this->sniff($bin) ?? ($hintMime !== null ? strtolower(trim(explode(';', $hintMime)[0])) : null);
        if ($mime === null || ! in_array($mime, self::MIMES, true)) {
            throw ToolException::badRequest('不是支持的图片格式（jpg / png / webp / gif / bmp）：'.$this->shortUrl($source));
        }

        return ['mime' => $mime, 'base64' => base64_encode($bin), 'bytes' => $bytes, 'source' => $source];
    }

    private function sniff(string $bin): ?string
    {
        $head = substr($bin, 0, 12);

        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($head, 'GIF8') => 'image/gif',
            str_starts_with($head, 'BM') => 'image/bmp',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    private function shortUrl(string $url): string
    {
        if (\App\Extensions\ExtName::enabled()) {
            // 报错会进运行记录：去掉账号口令、参数，和直接连在域名后面的话；剩下的还像密钥就整个不写
            $url = (string) preg_replace(['#^(\w+://)[^/@]*@#', '/[?\#].*$/s', '#^(\w+://[\w.\-:\[\]]*)[^\w.\-:\[\]/].*$#s'], ['$1', '', '$1'], $url);
            if (\App\Extensions\SecretScanner::hitUrl($url)) {
                $url = '（地址里像是有密钥，没有写出来）';
            }
        }

        return mb_strlen($url) > 80 ? mb_substr($url, 0, 77).'…' : $url;
    }
}
