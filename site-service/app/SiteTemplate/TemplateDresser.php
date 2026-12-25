<?php

namespace App\SiteTemplate;

use Throwable;

/**
 * 给 AI 起稿的三套方案各挑一套合适的现成模板（契约 74 §8）。内容和区块顺序还是 AI 的，只换样子。
 * 不调用 AI：按行业词打分。合适的不够三套就用分数低一些的补；一套都换不成就原样返回。
 */
class TemplateDresser
{
    /** 向导里的行业 → 找模板用的词（行业名和客户写的主营业务也会一起比） */
    private const WORDS = [
        'safety' => ['安全', '检测', '环保', '咨询'],
        'manufacturing' => ['制造', '机械', '设备', '五金'],
        'general' => ['咨询', '服务', '软件', '科技'],
    ];

    public function __construct(private readonly TemplateCatalog $catalog, private readonly TemplateSwitcher $switcher) {}

    /**
     * @param  list<array<string, mixed>>  $plans  起稿结果 plans[]
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>
     */
    public function dress(array $plans, array $input): array
    {
        $rank = $this->rank((string) ($input['industry'] ?? ''), (string) ($input['business'] ?? ''));
        if (count($rank) < count($plans) || $plans === []) {
            return $plans;
        }
        $from = (max(1, (int) ($input['round'] ?? 1)) - 1) * count($plans);
        foreach ($plans as $i => $p) {
            $t = $rank[($from + $i) % count($rank)];
            try {
                $plans[$i] = ['name' => '方案 '.$p['key'].' · '.$t['name'], 'theme' => $t['key'], 'summary' => mb_substr((string) $t['description'], 0, 60),
                    'config' => $this->switcher->plan($p['config'], $t['key'], 'template')['config']] + $p;
            } catch (Throwable) {
                // 这一套换不成就用原来的
            }
        }

        return $plans;
    }

    /** @return list<array<string, mixed>> 最合适的在前面；同分按名字，保证同样的输入结果一样 */
    private function rank(string $industry, string $business): array
    {
        $words = self::WORDS[$industry] ?? [];
        $all = array_values(array_filter($this->catalog->open(), fn (array $t): bool => (bool) ($t['template'] ?? false)));
        $score = [];
        foreach ($all as $t) {
            $n = 0;
            foreach ($t['industry'] as $k) {
                $n += (in_array($k, $words, true) ? 2 : 0) + ($business !== '' && str_contains($business, $k) ? 3 : 0);
            }
            $score[$t['key']] = $n;
        }
        usort($all, fn (array $a, array $b): int => [$score[$b['key']], $a['key']] <=> [$score[$a['key']], $b['key']]);

        return $all;
    }
}
