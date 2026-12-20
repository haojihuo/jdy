<?php

namespace App\Support;

use App\Models\OssFile;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 审计修复 Z-009 / Z-037 / Z-129 / Z-147（overlay 新增文件）：oss-service 的上传策略。
 *
 * 上游把客户端文件名的扩展名原样拼进落盘路径、把客户端自报的 MIME 存库，除合同附件外不做任何类型校验，
 * 文件又落在公网可达的 /storage/ 下：传 .php 可能被执行，传 .html / .svg 会在主站同源里跑脚本。
 *
 * 分两档：
 *   - 硬拒绝（没有开关）：可执行、可同源渲染的类型，按扩展名和 finfo 识别的内容各判一次。这类上传没有正当用途。
 *   - 白名单 / 扩展名与内容一致性 / 大小 / 容量：会影响现有正常使用，先「可配置、默认只记日志」，
 *     看一段时间日志再由人打开（OSS_UPLOAD_ALLOWLIST_ENFORCE / OSS_QUOTA_ENFORCE）。
 *
 * 真正的 RCE 止血在 nginx（/storage/ 不交给 php-fpm、非图片强制下载），这里是第二道，不能替代。
 */
final class Jdy2OssUploadPolicy
{
    private const DANGEROUS_EXTENSIONS = [
        'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar', 'pht', 'phps',
        'html', 'htm', 'xhtml', 'shtml', 'xht', 'svg', 'svgz',
        'js', 'mjs', 'cjs', 'jsp', 'jspx', 'asp', 'aspx', 'cgi',
        'htaccess', 'htpasswd', 'exe', 'dll', 'bat', 'cmd', 'com', 'msi', 'jar', 'war', 'swf',
        'mht', 'mhtml', 'hta', // 网页存档，双击就在浏览器里打开
    ];

    private const DANGEROUS_MIMES = [
        'text/x-php', 'application/x-php', 'application/x-httpd-php', 'text/html', 'application/xhtml+xml',
        'image/svg+xml', 'text/javascript', 'application/javascript', 'application/x-javascript',
        'text/x-shellscript', 'application/x-sh', 'application/x-executable', 'application/x-dosexec',
        'application/x-sharedlib', 'application/x-mach-binary', 'application/java-archive',
    ];

    /** OSS_UPLOAD_ALLOWED_EXTENSIONS 没配时用的白名单：表单附件里常见的办公类型 */
    private const DEFAULT_ALLOWED_EXTENSIONS = [
        'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'heic', 'heif', 'tif', 'tiff', 'ico',
        'pdf', 'ofd', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'wps', 'et', 'dps', 'rtf',
        'txt', 'csv', 'md', 'json', 'xml', 'log',
        'zip', 'rar', '7z', 'gz', 'tar',
        'mp3', 'wav', 'm4a', 'amr', 'aac', 'mp4', 'mov', 'avi', 'mkv', 'webm', 'wmv',
        'dwg', 'dxf', 'psd',
    ];

    /** 扩展名 → finfo 应识别出的类型（只列识别稳定的几种；其余类型不做一致性判断） */
    private const EXPECTED_MIMES = [
        'jpg' => ['image/jpeg'],
        'jpeg' => ['image/jpeg'],
        'png' => ['image/png'],
        'gif' => ['image/gif'],
        'webp' => ['image/webp'],
        'bmp' => ['image/bmp', 'image/x-ms-bmp'],
        'pdf' => ['application/pdf'],
    ];

    /** 浏览器可以直接内联展示而不会执行脚本的类型；其余一律按附件下载 */
    private const INLINE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'application/pdf'];

    /** 分片上传开始时先看文件名：可执行、可同源渲染的扩展名不用等传完再拒。内容在收齐后由 check() 判。 */
    public static function checkName(string $filename): ?JsonResponse
    {
        $ext = substr((string) preg_replace('/[^a-z0-9]/', '', strtolower(pathinfo($filename, PATHINFO_EXTENSION))), 0, 10);

        return in_array($ext, self::DANGEROUS_EXTENSIONS, true) ? self::reject('不支持上传该类型的文件') : null;
    }

    /**
     * 上传前检查。返回 null 表示放行；返回响应表示拒绝。
     */
    public static function check(UploadedFile $file, int $enterpriseId, ?string $bizDomain = null): ?JsonResponse
    {
        $ext = self::normalizedExtension($file);
        $mime = self::detectMime($file);
        $context = ['enterprise_id' => $enterpriseId, 'extension' => $ext, 'detected_mime' => $mime, 'size' => (int) $file->getSize()];

        // 1) 硬拒绝
        $reason = self::dangerousReason($file, $ext, $mime);
        if ($reason !== null) {
            Log::warning('jdy2.oss_upload.rejected_dangerous', $context + ['reason' => $reason]);

            return self::reject('不支持上传该类型的文件');
        }

        // 审批签名只能是图片：它会直接显示在审批记录和打印件里
        if ($bizDomain === 'approval-signature' && ! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return self::reject('签名只能是 PNG、JPG 或 WEBP 图片');
        }

        // 2) 白名单与一致性（默认只记日志）
        $allowed = (array) config('jdy2_oss.upload_allowed_extensions', []);
        if ($allowed === []) {
            $allowed = self::DEFAULT_ALLOWED_EXTENSIONS;
        }
        $enforceAllowlist = (bool) config('jdy2_oss.upload_allowlist_enforce', false);
        $problem = null;
        if ($ext === '' || ! in_array($ext, $allowed, true)) {
            $problem = 'extension_not_allowed';
        } elseif (isset(self::EXPECTED_MIMES[$ext]) && ! in_array($mime, self::EXPECTED_MIMES[$ext], true)) {
            $problem = 'extension_content_mismatch';
        }
        if ($problem !== null) {
            Log::warning('jdy2.oss_upload.allowlist_'.($enforceAllowlist ? 'rejected' : 'would_reject'), $context + ['reason' => $problem]);
            if ($enforceAllowlist) {
                return self::reject($problem === 'extension_content_mismatch' ? '文件格式与实际内容不一致' : '不支持上传该类型的文件');
            }
        }

        // 3) 单文件大小与企业容量（默认只记日志；口径待业务确定）
        $enforceQuota = (bool) config('jdy2_oss.quota_enforce', false);
        $maxKb = (int) config('jdy2_oss.upload_max_kb', 0);
        $sizeBytes = (int) $file->getSize();
        if ($maxKb > 0 && $sizeBytes > $maxKb * 1024) {
            Log::warning('jdy2.oss_upload.size_'.($enforceQuota ? 'rejected' : 'would_reject'), $context + ['max_kb' => $maxKb]);
            if ($enforceQuota) {
                return self::reject('文件大小超过上限');
            }
        }
        $quotaMb = (int) config('jdy2_oss.enterprise_quota_mb', 0);
        if ($quotaMb > 0 && $enterpriseId > 0) {
            // 回收站里的文件物理上还占着空间，一起算；已物理删除的行不在表里
            $used = (int) OssFile::query()->withTrashed()->where('enterprise_id', $enterpriseId)->sum('size');
            if ($used + $sizeBytes > $quotaMb * 1024 * 1024) {
                Log::warning('jdy2.oss_upload.quota_'.($enforceQuota ? 'rejected' : 'would_reject'), $context + ['used_bytes' => $used, 'quota_mb' => $quotaMb]);
                if ($enforceQuota) {
                    return self::reject('企业附件容量已用完');
                }
            }
        }

        return null;
    }

    /**
     * 落盘用的扩展名（OssFileService::upload 的锚点补丁调用）：小写、只留字母数字、最长 10 位。
     * 危险扩展名在这里再挡一次——中间件没挂上（比如 Provider 没注册）时这是最后一道。
     */
    public static function safeExtension(UploadedFile $file): string
    {
        $ext = self::normalizedExtension($file);
        if (in_array($ext, self::DANGEROUS_EXTENSIONS, true)) {
            throw new HttpResponseException(self::reject('不支持上传该类型的文件'));
        }

        return $ext;
    }

    /** 存库用的类型：finfo 按内容识别，不用客户端自报的（Z-147）。 */
    public static function detectMime(UploadedFile $file): string
    {
        $path = $file->getRealPath();
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            $path = $file->getPathname();
        }
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return 'application/octet-stream';
        }
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! is_string($detected) || $detected === '') {
            return 'application/octet-stream';
        }
        $detected = strtolower(trim(strtok($detected, ';') ?: $detected));

        return $detected === '' ? 'application/octet-stream' : $detected;
    }

    /**
     * raw 接口的 Content-Disposition 类型：图片和 PDF 内联，其余按附件下载。
     * 老文件库里存的是客户端自报的类型，不可信，所以不在名单里的一律 attachment。
     */
    public static function disposition(?string $mime): string
    {
        $mime = strtolower(trim((string) $mime));

        return in_array($mime, self::INLINE_MIMES, true) ? 'inline' : 'attachment';
    }

    private static function normalizedExtension(UploadedFile $file): string
    {
        $ext = strtolower((string) $file->getClientOriginalExtension());
        $ext = (string) preg_replace('/[^a-z0-9]/', '', $ext);

        return substr($ext, 0, 10);
    }

    private static function dangerousReason(UploadedFile $file, string $ext, string $mime): ?string
    {
        if ($ext !== '' && in_array($ext, self::DANGEROUS_EXTENSIONS, true)) {
            return 'extension';
        }
        if (in_array($mime, self::DANGEROUS_MIMES, true)) {
            return 'content:'.$mime;
        }
        $path = $file->getRealPath();
        if (is_string($path) && $path !== '' && is_file($path)) {
            // finfo 对前面垫了几个字节的 PHP 识别不出来，再直接找一次开标签
            $head = (string) @file_get_contents($path, false, null, 0, 4096);
            if (stripos($head, '<?php') !== false) {
                return 'content:php-tag';
            }
            // XML 类内容里出现页面或脚本标签（改了扩展名的 svg / xhtml）；普通文本和二进制不查，避免误拒
            // 带命名空间前缀的写法（<x:script>）和 XHTML / SVG 命名空间声明也算（R1-11）
            if (in_array($mime, ['text/xml', 'application/xml'], true)
                && preg_match('#<(?:[a-z0-9_-]+:)?(?:script|svg|html|iframe|object|embed)\b|www\.w3\.org/(?:1999/xhtml|2000/svg)#i', $head) === 1) {
                return 'content:markup';
            }
            // 前面垫空白能骗过 finfo，浏览器却照样当网页；只看第一个非空白内容，正文里提到标签的文本不受影响（S06-13）
            if (preg_match('#^(?:<!--.*?-->\s*)*<(?:!doctype\s+html|html|head|body|script|svg|iframe)\b#is', self::firstContent($path)) === 1) {
                return 'content:padded-markup';
            }
        }

        return null;
    }

    /** 跳过开头的空白（最多 2MB）和 BOM，取后面 4KB */
    private static function firstContent(string $path): string
    {
        $h = @fopen($path, 'rb');
        if ($h === false) {
            return '';
        }
        try {
            for ($i = 0; $i < 32 && ! feof($h); $i++) {
                $rest = ltrim((string) fread($h, 65536), " \t\n\r\0\x0B\x0C\xEF\xBB\xBF");
                if ($rest !== '') {
                    return substr($rest.(string) fread($h, 4096), 0, 4096);
                }
            }
        } finally {
            fclose($h);
        }

        return '';
    }

    private static function reject(string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => ['file' => [$message]]], 422);
    }
}
