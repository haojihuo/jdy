<?php

namespace Tests\Feature;

/** S1 测试共用：开站、整份配置样例 */
trait SiteCoreSupport
{
    /** 开通并返回 [site, config] */
    protected function openSite(int $company = 101, int $user = 11, array $body = []): array
    {
        $r = $this->postJson('/api/v1/website/site', $body + ['name' => '海川评价'], $this->gatewayHeaders($company, $user));
        $r->assertStatus(201);

        return [$r->json('data.site'), $r->json('data.config')];
    }

    /** 在骨架上加：ICP、关于页、探针区块（带数据源）、留言表单绑定 */
    protected function richConfig(array $base, array $over = []): array
    {
        $c = $base;
        $c['info'] = ['company' => '海川评价', 'icp' => '津ICP备00000000号-1', 'phone' => '022-0000 0000'];
        $c['nav'] = [['title' => '首页', 'link' => 'page:home'], ['title' => '关于', 'link' => 'page:about']];
        $c['lead_form'] = ['system_id' => 5, 'column_id' => 7, 'map' => ['name' => 'f_name', 'phone' => 'f_phone', 'message' => 'f_msg', 'source' => 'f_src'], 'daily_limit' => 5];
        $c['pages'] = [
            ['key' => 'home', 'title' => '首页', 'path' => '', 'sections' => [
                ['id' => 'p1', 'type' => 's1_probe', 'variant' => 'plain', 'props' => ['title' => '首页探针', 'link' => 'page:about'],
                    'source' => ['system_id' => 5, 'column_id' => 8, 'map' => ['title' => 'f_t', 'body' => 'f_b'], 'limit' => 3]],
            ]],
            ['key' => 'about', 'title' => '关于我们', 'path' => 'about', 'sections' => [
                ['id' => 'p2', 'type' => 's1_probe', 'variant' => 'plain', 'props' => ['title' => '关于探针', 'link' => 'page:home#p1']],
            ]],
        ];

        return array_replace($c, $over);
    }

    protected function rows(int $n = 2): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = ['mongo_instance_id' => 'r'.$i, 'created_at' => '2026-12-0'.min(9, $i).' 10:00:00', 'root_values' => ['f_t' => '新闻'.$i, 'f_b' => '<p>正文'.$i.'</p>']];
        }

        return $out;
    }

    protected function saveConfig(array $config, int $company = 101, int $user = 11)
    {
        return $this->putJson('/api/v1/website/site/config', ['config' => $config], $this->gatewayHeaders($company, $user));
    }

    protected function publish(int $company = 101, int $user = 11)
    {
        return $this->postJson('/api/v1/website/publish', ['note' => 't'], $this->gatewayHeaders($company, $user));
    }

    protected function live(string $slug): string
    {
        return $this->publishRoot.'/_live/'.$slug;
    }
}
