<?php

namespace App\Support\Jdy2;

/**
 * 请求路径是不是「各层看法一致」的正常写法（overlay 新增文件，S13-1）。
 *
 * 路由、各个守卫、转发桥、下游服务对路径各有各的处理（解码、去空格、合并斜杠、消掉点段、去掉分号后半截……）。
 * 只要有一层的理解和别的层不同，就能让守卫看到 A、下游执行 B。这里不去猜哪一层会怎么理解，
 * 而是把所有「可能有两种理解」的写法在入口一次拒掉，后面各层看到的就是同一个路径。
 *
 * 判断对象是浏览器原样发来的路径（不含查询串），只看路径，不看参数：参数里的编码、斜杠、中文都不受影响。
 * 放行：中文及各国文字（编码或不编码）、带点的文件名（v1.2.pdf、a..b.pdf）、空格在中间的文件名、末尾一个斜杠、（）！，：～ 等中文标点。
 */
final class PathGate
{
    /** 与 ASCII 分隔符长得一样 / 归一后会变成分隔符的字符：．／＼％；？＃ ∕ ⁄ ․ ‥ … 不含（…是省略号，不归一成点段） */
    private const LOOKALIKE = '/[\x{FF0E}\x{FF0F}\x{FF3C}\x{FF05}\x{FF1B}\x{FF1F}\x{FF03}\x{2215}\x{2044}\x{29F8}\x{29F5}\x{2216}\x{FE68}\x{FE52}\x{FE54}\x{FE6A}\x{2024}\x{2025}\x{FF10}-\x{FF19}\x{FF21}-\x{FF3A}\x{FF41}-\x{FF5A}\x{FF3F}\x{FF0D}]/u';

    /** 看不见的字符：零宽、方向控制、BOM、软连字符 */
    private const INVISIBLE = '/[\x{00AD}\x{034F}\x{061C}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180E}\x{200B}-\x{200F}\x{2028}-\x{202E}\x{2060}-\x{206F}\x{FEFF}\x{FFF0}-\x{FFFB}]/u';

    /** 正常返回 null；不正常返回原因（只进日志，不回给调用方） */
    public static function reason(string $rawPath): ?string
    {
        if ($rawPath === '' || $rawPath === '/') {
            return null;
        }
        if ($rawPath[0] !== '/') {
            return 'not_absolute';
        }
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $rawPath) === 1) {
            return 'bad_percent';
        }
        // 字母、数字、点、减号、下划线不需要编码，正常客户端也不会编码；编码了说明想让按原文比对的守卫认不出来
        if (preg_match('/%(?:3[0-9]|4[1-9A-F]|5[0-9A]|6[1-9A-F]|7[0-9A]|2[DE]|5F)/i', $rawPath) === 1) {
            return 'encoded_plain_char';
        }
        $path = rawurldecode($rawPath);
        if (preg_match('/%[0-9A-Fa-f]{2}/', $path) === 1) {
            return 'double_encoded';
        }
        if (preg_match('//u', $path) !== 1) {
            return 'bad_utf8';
        }
        if (preg_match('/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', $path) === 1) {
            return 'control_char';
        }
        if (preg_match('#%2F#i', $rawPath) === 1) {
            return 'encoded_slash';
        }
        if (strpbrk($path, '\;?#') !== false) {
            return 'separator_char';
        }
        if (str_contains($path, '//')) {
            return 'multi_slash';
        }
        foreach (explode('/', $path) as $seg) {
            if ($seg === '') {
                continue; // 开头和末尾的一个斜杠
            }
            if (preg_match('/^[\s\x{00A0}\x{3000}]*\.{1,2}[\s\x{00A0}\x{3000}]*$/u', $seg) === 1) {
                return 'dot_segment';
            }
            // 段首段尾的空白会被一些层 trim 掉（\s 带 u 修饰时不含全角空格，单独列）
            if (preg_match('/^[\s\x{00A0}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]|[\s\x{00A0}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]$/u', $seg) === 1) {
                return 'edge_space';
            }
        }
        if (preg_match('#^/index\.php(?:/|$)#i', $path) === 1) {
            return 'front_controller';
        }
        if (preg_match(self::INVISIBLE, $path) === 1) {
            return 'invisible_char';
        }
        // 文件地址（/storage 等）可以有全角文件名；接口地址里只有编号和代码，出现形似分隔符或全角字母数字一律不认
        if (preg_match('#^/api(?:/|$)#i', $path) === 1 && preg_match(self::LOOKALIKE, $path) === 1) {
            return 'lookalike_char';
        }

        return null;
    }
}
