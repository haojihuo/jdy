<?php

namespace App\SiteTemplate\Console;

use App\Site\Publish\PublishFs;
use App\SiteTemplate\TemplateCatalog;
use Illuminate\Console\Command;

/** 模板墙的封面截图：截图在做模板时拍好、随程序包走；这里负责查过期、记指纹、上线时放到公共目录 */
class TemplateCovers extends Command
{
    protected $signature = 'site:template-covers {--check : 只检查有没有缺的、过期的} {--stamp=* : 刚拍完这几套，记下指纹（制作时用）} {--fingerprint= : 打印一套的指纹}';

    protected $description = '官网模板：封面截图的检查和上线';

    public function handle(TemplateCatalog $catalog, PublishFs $fs): int
    {
        if ($this->option('fingerprint')) {
            $this->line($catalog->fingerprint((string) $this->option('fingerprint')));

            return self::SUCCESS;
        }
        foreach ((array) $this->option('stamp') as $key) {
            $dir = $catalog->find((string) $key)['dir'].'/cover';
            $meta = ['fingerprint' => $catalog->fingerprint((string) $key), 'pc' => (string) @hash_file('sha256', $dir.'/pc.webp'), 'm' => (string) @hash_file('sha256', $dir.'/m.webp')];
            file_put_contents($dir.'/cover.json', json_encode($meta, JSON_PRETTY_PRINT)."\n");
            $this->info("{$key}：记好了");
        }
        if ($this->option('stamp') !== []) {
            return self::SUCCESS;
        }
        $problems = $catalog->coverProblems();
        foreach ($problems as $p) {
            $this->error($p);
        }
        if ($this->option('check')) {
            $this->info($problems === [] ? '封面都是最新的' : '共 '.count($problems).' 个问题');

            return $problems === [] ? self::SUCCESS : self::FAILURE;
        }
        if ($problems !== []) {
            $this->error('先把上面的问题处理完再上线，一张都没有复制');

            return self::FAILURE;
        }
        $fs->ensureRoot();
        $to = $fs->root().'/'.config('site_library.dir');
        is_dir($to) || mkdir($to, 0755, true);
        $new = $same = 0;
        foreach ($catalog->all() as $key => $t) {
            foreach (['pc', 'm'] as $size) {
                $from = $t['dir'].'/cover/'.$size.'.webp';
                $name = TemplateCatalog::coverName($key, $size, $from);
                if (is_file($to.'/'.$name)) {
                    $same++;

                    continue;
                }
                $tmp = $to.'/.'.$name.'.'.getmypid();
                if (! copy($from, $tmp) || ! chmod($tmp, 0644) || ! rename($tmp, $to.'/'.$name)) {
                    $this->error("{$key}：{$size} 没有复制成功");

                    return self::FAILURE;
                }
                $new++;
            }
        }
        $this->info("封面上线：新增 {$new} 张，已有 {$same} 张。旧文件不删，正在看的人不会坏图");

        return self::SUCCESS;
    }
}
