<?php

namespace App\Console\Commands;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Render\TemplateLint;
use Illuminate\Console\Command;

/** 模板安全检查（S1-接口 §4.1 硬规则）：区块 / 主题 / 子页面模板 */
class SiteLint extends Command
{
    protected $signature = 'site:lint';

    protected $description = '检查区块、主题、子页面模板是否符合安全规则';

    public function handle(SectionRegistry $sections, ThemeRegistry $themes): int
    {
        $problems = TemplateLint::run($sections, $themes);
        foreach ($problems as $p) {
            $this->error($p);
        }
        $this->line(count($problems) === 0 ? 'ok' : count($problems).' problem(s)');

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
