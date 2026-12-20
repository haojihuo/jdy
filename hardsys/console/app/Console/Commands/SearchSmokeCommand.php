<?php

namespace App\Console\Commands;

use App\Research\Search\KimiFetcher;
use App\Research\Search\SearchHub;
use Illuminate\Console\Command;
use Throwable;

/** hs:search-smoke {query} —— 多路搜索并集 + 可选抓第一条。 */
class SearchSmokeCommand extends Command
{
    protected $signature = 'hs:search-smoke {query=GB/T 33000 企业安全生产标准化基本规范} {--count=5} {--fetch}';

    protected $description = '搜索连通性冒烟：多路并发、去重、互证计数';

    public function handle(SearchHub $hub, KimiFetcher $fetcher): int
    {
        $this->line('已启用搜索源：'.implode(', ', $hub->providerNames()));
        $t0 = hrtime(true);
        $r = $hub->search((string) $this->argument('query'), (int) $this->option('count'));
        $ms = (int) ((hrtime(true) - $t0) / 1e6);
        foreach ($r['per_provider'] as $p => $n) {
            $this->line(sprintf('  %-8s %s', $p, is_int($n) ? "{$n} 条" : $n));
        }
        $rows = [];
        foreach (array_slice($r['results'], 0, 10) as $it) {
            $rows[] = [implode('+', $it['sources']), mb_substr($it['title'], 0, 36), mb_substr($it['url'], 0, 60)];
        }
        $this->table(['sources', 'title', 'url'], $rows);
        $this->line(sprintf('合并后 %d 条，耗时 %d ms', count($r['results']), $ms));

        if ($this->option('fetch') && $r['results'] !== []) {
            $url = (string) $r['results'][0]['url'];
            try {
                $page = $fetcher->fetch($url);
                $this->line(sprintf('抓取 %s：标题「%s」，%d 字', $url, $page['title'], $page['length']));
            } catch (Throwable $e) {
                $this->error('抓取失败：'.$e->getMessage());
            }
        }

        return $r['results'] === [] ? self::FAILURE : self::SUCCESS;
    }
}
