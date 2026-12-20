<?php

namespace App\WebOffice;

/**
 * 按文件头判断「拉回来的东西确实是这个扩展名的文档」（对应审计 Z-055）。
 *
 * 只用在按地址登记这条路上：那里的文件名是调用者给的，不看内容的话，把任何接口的回包起名叫 a.txt
 * 就能登记进来再下载走。上传和编辑器保存的字节是调用者自己的，不在这里校验。
 */
final class ContentSniffer
{
    private const ZIP = "PK\x03\x04";

    private const OLE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /** OOXML / ODF：一定是 zip */
    private const ZIP_ONLY = ['docx', 'dotx', 'xlsx', 'xlsm', 'xltx', 'pptx', 'potx', 'ppsx', 'odt', 'ods', 'odp'];

    /** 老的二进制格式和 WPS 自有格式：OLE 复合文档；新版 WPS 也可能存成 zip，两种都认 */
    private const OLE_OR_ZIP = ['doc', 'dot', 'xls', 'xlt', 'ppt', 'pot', 'pps', 'wps', 'wpt', 'et', 'ett', 'dps', 'dpt'];

    public static function matches(string $name, string $bytes): bool
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $head = substr($bytes, 0, 1024);

        if (in_array($ext, self::ZIP_ONLY, true)) {
            return str_starts_with($head, self::ZIP);
        }
        if (in_array($ext, self::OLE_OR_ZIP, true)) {
            return str_starts_with($head, self::OLE) || str_starts_with($head, self::ZIP);
        }
        if ($ext === 'pdf') {
            // 规范允许 %PDF- 前面有少量杂字节
            return str_contains($head, '%PDF-');
        }
        if ($ext === 'rtf') {
            return str_starts_with(ltrim($head), '{\\rtf');
        }
        if ($ext === 'txt' || $ext === 'csv') {
            // 纯文本没有文件头可认。能做的是把「明显是接口回包或网页」的挡掉：
            // 二进制内容、以 { [ < 开头的 JSON / HTML / XML。
            if (str_contains($head, "\x00")) {
                return false;
            }
            $text = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $head) ?? $head);

            return $text === '' || ! in_array($text[0], ['{', '[', '<'], true);
        }

        return false;
    }
}
