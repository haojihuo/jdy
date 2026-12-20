<?php

namespace App\Tools\Runtime;

/**
 * 下载表单附件（Word / Excel / PDF / 文本）成二进制。白名单与防内网规则在 SafeHttpFetcher，与 ImageFetcher 共用。
 */
class FileFetcher
{
    /**
     * @return array{bytes: string, mime: string, name: string, source: string, size: int}
     */
    public function fetch(string $source, string $nameHint = ''): array
    {
        $source = trim($source);
        if ($source === '') {
            throw ToolException::badRequest('文件地址为空');
        }

        $maxBytes = max(1, (int) config('tools.file.max_mb', 15)) * 1024 * 1024;

        if (str_starts_with($source, 'data:')) {
            return $this->fromDataUrl($source, $nameHint, $maxBytes);
        }

        $local = $this->readLocal($source);
        if ($local !== null) {
            return $this->pack($local, $source, $nameHint, $maxBytes);
        }
        if (str_starts_with($source, '/')) {
            $base = rtrim((string) config('tools.image.public_base', ''), '/');
            if ($base === '') {
                throw ToolException::badRequest('文件是相对地址但未配置站点地址（JDY2_PUBLIC_BASE）');
            }
            $source = $base.$source;
        }

        // 校验、固定解析结果、逐跳跟重定向都在 SafeHttpFetcher 里（审计 Z-046）
        $response = $this->http()->get($source, (int) config('tools.file.timeout', 30), '文件', $maxBytes);
        if ($response['status'] < 200 || $response['status'] >= 300) {
            throw ToolException::badRequest('下载文件失败（HTTP '.$response['status'].'）');
        }

        $name = $nameHint !== '' ? $nameHint : basename(parse_url($source, PHP_URL_PATH) ?: 'file');
        $hintMime = $response['content_type'];

        return $this->pack($response['body'], $source, $name, $maxBytes, $hintMime);
    }

    /**
     * @return array{bytes: string, mime: string, name: string, source: string, size: int}
     */
    private function fromDataUrl(string $url, string $nameHint, int $maxBytes): array
    {
        if (preg_match('#^data:([^;,]+)?(;base64)?,(.+)$#is', $url, $m) !== 1) {
            throw ToolException::badRequest('文件 data URL 格式不正确');
        }
        $mime = strtolower(trim((string) ($m[1] ?: 'application/octet-stream')));
        $bin = str_contains(strtolower((string) $m[2]), 'base64')
            ? base64_decode($m[3], true)
            : rawurldecode($m[3]);
        if ($bin === false) {
            throw ToolException::badRequest('文件 data URL 无法解码');
        }

        return $this->pack($bin, 'data:', $nameHint !== '' ? $nameHint : 'file', $maxBytes, $mime);
    }

    /**
     * @return array{bytes: string, mime: string, name: string, source: string, size: int}
     */
    private function pack(string $bin, string $source, string $name, int $maxBytes, ?string $hintMime = null): array
    {
        $size = strlen($bin);
        if ($size === 0) {
            throw ToolException::badRequest('文件内容为空');
        }
        if ($size > $maxBytes) {
            throw ToolException::badRequest(sprintf('文件超过 %d MB 上限', (int) ($maxBytes / 1024 / 1024)));
        }
        $mime = $this->sniff($bin, $name) ?? ($hintMime !== null ? strtolower(trim(explode(';', $hintMime)[0])) : 'application/octet-stream');

        return [
            'bytes' => $bin,
            'mime' => $mime,
            'name' => $name !== '' ? $name : 'file',
            'source' => $source,
            'size' => $size,
        ];
    }

    private function sniff(string $bin, string $name): ?string
    {
        $head = substr($bin, 0, 8);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if (str_starts_with($bin, '%PDF')) {
            return 'application/pdf';
        }
        if (str_starts_with($head, "PK\x03\x04")) {
            return match ($ext) {
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                default => 'application/zip',
            };
        }

        return match ($ext) {
            'txt', 'md', 'csv', 'log' => 'text/plain',
            'json' => 'application/json',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'pdf' => 'application/pdf',
            default => null,
        };
    }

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
        if ($rel === '' || str_contains($rel, "\0") || in_array('..', explode('/', str_replace('\\', '/', $rel)), true)) {
            return null;
        }
        $path = $root.'/'.$rel;
        if (! is_file($path)) {
            return null;
        }

        return (string) file_get_contents($path);
    }

    /** @return list<string> */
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

    private function http(): SafeHttpFetcher
    {
        return app(SafeHttpFetcher::class);
    }
}
