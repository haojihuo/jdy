<?php

namespace App\SiteLibrary\Console;

use App\Site\Publish\PublishFs;
use App\SiteLibrary\LibraryCatalog;
use App\SiteLibrary\Models\LibraryItem;
use Illuminate\Console\Command;

/** 给平台素材补小尺寸（官网模板按屏幕大小取图，契约 74 §4）。用库里现有的图缩小，不联网；原来三个尺寸的文件和记录不动。 */
class LibrarySizes extends Command
{
    private const SIZES = ['pc1280' => ['pc', 1280, 76], 'm720' => ['m', 720, 76], 'm480' => ['m', 480, 74]];

    protected $signature = 'site:library-sizes {--id=* : 只处理这些图片} {--force : 已经有的也重做}';

    protected $description = '官网平台素材库：补小尺寸图片';

    public function handle(PublishFs $fs, LibraryCatalog $catalog): int
    {
        $dir = $fs->root().'/'.config('site_library.dir');
        $made = $bad = 0;
        $q = LibraryItem::query()->orderBy('id');
        if ($this->option('id') !== []) {
            $q->whereIn('id', (array) $this->option('id'));
        }
        foreach ($q->cursor() as $item) {
            $files = $item->files;
            foreach (self::SIZES as $size => [$from, $w, $quality]) {
                if (isset($files[$size]) && ! $this->option('force')) {
                    continue;
                }
                $src = is_string($files[$from]['file'] ?? null) ? $dir.'/'.basename($files[$from]['file']) : '';
                $im = is_file($src) ? @imagecreatefromwebp($src) : false;
                if ($im === false) {
                    $bad++;
                    $this->warn($item->id.' '.$from.'：原图读不出来，跳过');

                    continue;
                }
                $out = imagescale($im, $w, (int) round(imagesy($im) * $w / imagesx($im)), IMG_BICUBIC);
                ob_start();
                imagewebp($out, null, $quality);
                $data = (string) ob_get_clean();
                $name = $item->id.'-'.$size.'.'.substr(hash('sha256', $data), 0, 16).'.webp';
                $fs->write($dir, $name, $data);
                $files[$size] = ['file' => $name, 'bytes' => strlen($data)];
                $made++;
            }
            if ($files != $item->files) {
                $item->files = $files;
                $item->save();
            }
        }
        $catalog->forget();
        $this->info("补了 {$made} 张小图".($bad > 0 ? "，{$bad} 张原图有问题" : ''));

        return $bad > 0 ? self::FAILURE : self::SUCCESS;
    }
}
