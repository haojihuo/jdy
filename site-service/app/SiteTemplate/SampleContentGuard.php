<?php

namespace App\SiteTemplate;

use App\Site\Models\Site;
use App\Site\Publish\GuardResult;
use App\Site\Publish\PublishGuard;
use App\Site\Support\SiteActor;
use Illuminate\Support\Facades\DB;

/** 用示例内容开通的官网：案例、数据这些还是示例里的假内容时不让发布，免得把编出来的东西当真的放出去 */
class SampleContentGuard implements PublishGuard
{
    /** 会被当成事实的区块 */
    private const FACTS = ['stats', 'case_wall', 'news_list', 'certificates', 'team', 'partners', 'text_image', 'timeline', 'disclosure', 'downloads', 'jobs'];

    public function __construct(private readonly DemoSite $demo, private readonly TemplateCatalog $catalog) {}

    public function check(Site $site, array $config, SiteActor $actor): GuardResult
    {
        $key = DB::table('site_template_switches')->where('site_id', $site->id)->where('from_theme', '')->orderByDesc('id')->value('to_theme');
        if ($key === null) {
            return GuardResult::allow();
        }
        try {
            $sample = self::texts($this->demo->config((string) $key, $this->catalog->demoOf((string) $key)));
        } catch (\Throwable) {
            return GuardResult::allow();   // 模板已经删了，没得比
        }
        $left = [];
        foreach ((array) ($config['pages'] ?? []) as $p) {
            foreach ((array) ($p['sections'] ?? []) as $s) {
                if (($s['visible'] ?? true) && in_array($s['type'] ?? '', self::FACTS, true) && empty($s['source'])
                    && array_intersect_key(self::texts(['x' => $s]), $sample) !== []) {
                    $left[] = '「'.($p['title'] ?? '').'」页的「'.(($s['props']['title'] ?? '') !== '' ? $s['props']['title'] : ($s['type'] ?? '')).'」';
                }
            }
        }

        return $left === [] ? GuardResult::allow()
            : GuardResult::reject(['还有 '.count($left).' 块是模板自带的示例内容：'.implode('、', array_slice($left, 0, 6)).(count($left) > 6 ? ' 等' : '').'。改成自己的，或者删掉、隐藏，再发布']);
    }

    /** 区块里能当真的文字（标题不算，标题可以沿用） @return array<string, true> */
    private static function texts(array $config): array
    {
        $out = [];
        $walk = function (array $a) use (&$walk, &$out): void {
            foreach ($a as $k => $v) {
                if (is_array($v)) {
                    $walk($v);
                } elseif (is_string($v) && (in_array($k, ['body', 'desc', 'summary', 'client', 'bio'], true) && mb_strlen($v) >= 4 || $k === 'value')) {
                    $out[$k.'|'.trim(strip_tags($v)).($k === 'value' ? '|'.($a['unit'] ?? '').'|'.($a['label'] ?? '') : '')] = true;
                }
            }
        };
        $walk(isset($config['pages']) ? $config['pages'] : $config);

        return $out;
    }
}
