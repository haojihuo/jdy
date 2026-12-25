<?php

namespace App\SiteTemplate\Console;

use App\Site\Catalog\ThemeRegistry;
use App\SiteTemplate\DemoSite;
use Illuminate\Console\Command;

/** 把模板的示例网页写成静态文件，做截图、量大小用（开发时用，不对外） */
class TemplateDump extends Command
{
    protected $signature = 'site:template-dump {dir : 输出目录} {--key=* : 只出这几套} {--content= : 用这套模板的示例内容，旧主题也能出}';

    protected $description = '官网模板：导出示例网页';

    public function handle(ThemeRegistry $themes, DemoSite $demo): int
    {
        $from = $this->option('content') ? (string) $this->option('content') : null;
        foreach ($themes->all() as $key => $t) {
            if ((! ($t['template'] ?? false) && ! $from) || ($this->option('key') !== [] && ! in_array($key, (array) $this->option('key'), true))) {
                continue;
            }
            $n = 0;
            foreach ($demo->files($key, $from) as $rel => $data) {
                $to = rtrim((string) $this->argument('dir'), '/').'/'.$key.'/'.$rel;
                is_dir(dirname($to)) || mkdir(dirname($to), 0755, true);
                file_put_contents($to, $data);
                $n++;
            }
            $this->info("{$key}：{$n} 个文件");
        }

        return self::SUCCESS;
    }
}
