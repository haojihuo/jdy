<?php

namespace App\SiteDomain\Services;

use App\Site\Models\Site;
use App\Site\Publish\PublishFs;

/** 有自有主域名时写 sitemap.xml 并在 robots.txt 里指过去；没有就什么都不做（平台地址在子路径下，robots 不起作用）。 */
final class SeoFiles
{
    /** 由 StaticBuilder::buildAll 在写完页面后调用。返回多写的文件数 */
    public static function write(Site $site, string $dir, PublishFs $fs): int
    {
        $host = PrimaryDomain::of((int) $site->id);
        if ($host === null) {
            return 0;
        }
        $urls = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if ($f->isFile() && $f->getFilename() === 'index.html') {
                $rel = substr($f->getPathname(), strlen($dir) + 1, -strlen('index.html'));
                $urls[] = 'https://'.$host.'/'.implode('/', array_map('rawurlencode', explode('/', $rel)));
            }
        }
        sort($urls);
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n".'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach (array_slice($urls, 0, 45000) as $u) {
            $xml .= '<url><loc>'.htmlspecialchars($u, ENT_XML1 | ENT_QUOTES, 'UTF-8')."</loc></url>\n";
        }
        $fs->write($dir, 'sitemap.xml', $xml.'</urlset>'."\n");
        $fs->write($dir, 'robots.txt', "User-agent: *\nAllow: /\nSitemap: https://{$host}/sitemap.xml\n");

        return 1;
    }
}
