<?php

declare(strict_types=1);

namespace Jdy2\Release\Export;

/** 网页内容里的图片地址，指的是不是文件服务里这家企业的附件。地址里第一段就是企业编号；真有没有，由文件服务那一步再核对。 */
final class OwnFile
{
    /** @return string|null 存储路径；不是这家的附件回 null */
    public static function key(string $url, int $company): ?string
    {
        $path = rawurldecode((string) parse_url($url, PHP_URL_PATH));

        return preg_match('#/storage/('.$company.'/[^\x00-\x1f]+)$#u', $path, $m) === 1 && Names::safe($m[1]) ? $m[1] : null;
    }
}
