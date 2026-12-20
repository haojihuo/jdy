<?php

namespace App\Pm\Requirements;

use App\Models\HsPmSession;
use App\Models\HsRequirement;

/**
 * 结构化需求清单 + 检查表 + 完整度（方案 §3.1）。
 * 完整度 = Σ(权重 × 置信度) / Σ权重 − 开放问题扣分；每次改动落一个新版本（可回看历史）。
 */
final class RequirementsStore
{
    public const CATEGORIES = ['roles', 'entities', 'flows', 'pages', 'integrations', 'nfr', 'open_questions'];

    public const TARGET = 95.0;

    /** 每条开放问题扣的百分点 */
    public const OPEN_QUESTION_PENALTY = 1.0;

    public function current(HsPmSession $s): HsRequirement
    {
        $row = HsRequirement::query()->where('session_id', $s->id)->orderByDesc('version')->first();
        if ($row !== null) {
            return $row;
        }
        $domain = $s->domain ?: ChecklistLibrary::detectDomain($s->brief);

        return HsRequirement::query()->create([
            'session_id' => $s->id,
            'version' => 1,
            'items' => array_fill_keys(self::CATEGORIES, []),
            'checklist' => ChecklistLibrary::initial($domain),
            'completeness' => 0,
        ]);
    }

    /**
     * 应用一个补丁并落新版本。
     *
     * patch = {
     *   items: {roles: [{text, confidence, source, id?}], ...}       —— 追加 / 按 id 更新
     *   remove_item_ids: [..]
     *   checklist: [{key, confidence, answer, source}]                —— 更新置信度
     *   add_checklist: [{key, label, category, weight, ask, origin}]  —— 研究扩充
     * }
     *
     * @param  array<string, mixed>  $patch
     */
    public function apply(HsPmSession $s, array $patch, string $defaultSource = 'ai'): HsRequirement
    {
        $cur = $this->current($s);
        $items = $cur->items;
        $checklist = $cur->checklist;

        foreach ((array) ($patch['items'] ?? []) as $cat => $list) {
            if (! in_array($cat, self::CATEGORIES, true) || ! is_array($list)) {
                continue;
            }
            $items[$cat] ??= [];
            foreach ($list as $it) {
                if (! is_array($it) || trim((string) ($it['text'] ?? '')) === '') {
                    continue;
                }
                $row = [
                    'id' => (string) ($it['id'] ?? $this->nextId($items, $cat)),
                    'text' => mb_substr(trim((string) $it['text']), 0, 500),
                    'confidence' => $this->clamp((float) ($it['confidence'] ?? 0.6)),
                    'source' => (string) ($it['source'] ?? $defaultSource),
                ];
                foreach (['fields', 'states', 'ref', 'note', 'default'] as $extra) {
                    if (isset($it[$extra])) {
                        $row[$extra] = $it[$extra];
                    }
                }
                $idx = $this->indexOf($items[$cat], $row['id']);
                if ($idx === null) {
                    $items[$cat][] = $row;
                } else {
                    $items[$cat][$idx] = array_merge($items[$cat][$idx], $row);
                }
            }
        }
        foreach ((array) ($patch['remove_item_ids'] ?? []) as $rid) {
            foreach ($items as $cat => $list) {
                $items[$cat] = array_values(array_filter($list, fn (array $r): bool => ($r['id'] ?? '') !== (string) $rid));
            }
        }
        foreach ((array) ($patch['add_checklist'] ?? []) as $add) {
            if (! is_array($add) || empty($add['key']) || empty($add['label'])) {
                continue;
            }
            $key = preg_replace('/[^a-z0-9_.\-]/i', '', (string) $add['key']);
            if ($key === '' || $this->checklistIndex($checklist, $key) !== null) {
                continue;
            }
            $checklist[] = [
                'key' => $key,
                'label' => mb_substr((string) $add['label'], 0, 200),
                'category' => in_array($add['category'] ?? '', self::CATEGORIES, true) ? $add['category'] : 'entities',
                'weight' => max(1, min(5, (int) ($add['weight'] ?? 3))),
                'ask' => mb_substr((string) ($add['ask'] ?? $add['label']), 0, 300),
                'confidence' => $this->clamp((float) ($add['confidence'] ?? 0)),
                'source' => $add['source'] ?? null,
                'answer' => $add['answer'] ?? null,
                'origin' => (string) ($add['origin'] ?? 'research'),
                'ref' => $add['ref'] ?? null,
            ];
        }
        foreach ((array) ($patch['checklist'] ?? []) as $up) {
            if (! is_array($up) || empty($up['key'])) {
                continue;
            }
            $i = $this->checklistIndex($checklist, (string) $up['key']);
            if ($i === null) {
                continue;
            }
            if (array_key_exists('confidence', $up)) {
                $checklist[$i]['confidence'] = $this->clamp((float) $up['confidence']);
            }
            if (array_key_exists('answer', $up)) {
                $checklist[$i]['answer'] = $up['answer'] === null ? null : mb_substr((string) $up['answer'], 0, 1000);
            }
            if (array_key_exists('source', $up)) {
                $checklist[$i]['source'] = $up['source'];
            }
        }

        return $this->persist($s, $cur, $items, $checklist);
    }

    /** 用户答题：置信度 1、来源 user。 */
    public function answer(HsPmSession $s, string $checklistKey, string $answer): HsRequirement
    {
        return $this->apply($s, ['checklist' => [['key' => $checklistKey, 'confidence' => 1.0, 'answer' => $answer, 'source' => 'user']]]);
    }

    /**
     * 「你看着办」：所有未达标项取推荐默认值；默认值进 open_questions（计划书第 9 节）。
     *
     * @param  array<string, string>  $defaults  key => 默认答案（没有的用 ask 原文 + 「按推荐默认」）
     */
    public function applyDefaults(HsPmSession $s, array $defaults = []): HsRequirement
    {
        $cur = $this->current($s);
        $patch = ['checklist' => [], 'items' => ['open_questions' => []]];
        foreach ($cur->checklist as $it) {
            if ((float) ($it['confidence'] ?? 0) >= 0.95) {
                continue;
            }
            $ans = $defaults[$it['key']] ?? ('按推荐默认处理：'.$it['label']);
            $patch['checklist'][] = ['key' => $it['key'], 'confidence' => 1.0, 'answer' => $ans, 'source' => 'default'];
            $patch['items']['open_questions'][] = ['id' => 'OQ-'.$it['key'], 'text' => $it['label'].' —— 未确认，默认：'.$ans, 'confidence' => 1.0, 'source' => 'default', 'default' => $ans];
        }
        $cur = $this->apply($s, $patch, 'default');

        // 取默认后开放问题不再扣分（它们已经有确定的默认处理）
        return $this->persist($s, $cur, $cur->items, $cur->checklist, true);
    }

    /** @return array{completeness: float, weight_total: float, weight_done: float, open: int, by_category: array<string, float>} */
    public function completeness(HsRequirement $r, bool $openQuestionsResolved = false): array
    {
        $wt = 0.0;
        $wd = 0.0;
        $byCat = [];
        foreach ($r->checklist as $it) {
            $w = (float) ($it['weight'] ?? 3);
            $c = $this->clamp((float) ($it['confidence'] ?? 0));
            $wt += $w;
            $wd += $w * $c;
            $cat = (string) ($it['category'] ?? 'other');
            $byCat[$cat] ??= [0.0, 0.0];
            $byCat[$cat][0] += $w;
            $byCat[$cat][1] += $w * $c;
        }
        $open = 0;
        foreach ((array) ($r->items['open_questions'] ?? []) as $q) {
            if (! $openQuestionsResolved && ($q['source'] ?? '') !== 'default') {
                $open++;
            }
        }
        $pct = $wt > 0 ? $wd / $wt * 100 : 0.0;
        $pct = max(0.0, $pct - $open * self::OPEN_QUESTION_PENALTY);

        return [
            'completeness' => round($pct, 2),
            'weight_total' => $wt,
            'weight_done' => round($wd, 2),
            'open' => $open,
            'by_category' => array_map(fn (array $v): float => $v[0] > 0 ? round($v[1] / $v[0] * 100, 1) : 0.0, $byCat),
        ];
    }

    /** 置信度低且权重高的在前（给 PM 决定先问什么）。 @return list<array<string, mixed>> */
    public function gaps(HsRequirement $r, float $below = 0.8): array
    {
        $gaps = array_values(array_filter($r->checklist, fn (array $it): bool => (float) ($it['confidence'] ?? 0) < $below));
        usort($gaps, fn (array $a, array $b): int => (($b['weight'] ?? 3) * (1 - ($b['confidence'] ?? 0))) <=> (($a['weight'] ?? 3) * (1 - ($a['confidence'] ?? 0))));

        return $gaps;
    }

    private function persist(HsPmSession $s, HsRequirement $prev, array $items, array $checklist, bool $resolvedOpen = false): HsRequirement
    {
        $tmp = new HsRequirement(['items' => $items, 'checklist' => $checklist]);
        $c = $this->completeness($tmp, $resolvedOpen);
        $row = HsRequirement::query()->create([
            'session_id' => $s->id,
            'version' => $prev->version + 1,
            'items' => $items,
            'checklist' => array_values($checklist),
            'completeness' => $c['completeness'],
        ]);
        $s->setStats(['completeness' => $c['completeness']]);

        return $row;
    }

    private function nextId(array $items, string $cat): string
    {
        $prefix = match ($cat) {
            'roles' => 'RL', 'entities' => 'EN', 'flows' => 'FL', 'pages' => 'PG', 'integrations' => 'IN', 'nfr' => 'NF', default => 'OQ'
        };
        $max = 0;
        foreach ((array) ($items[$cat] ?? []) as $r) {
            if (preg_match('/^'.$prefix.'-(\d+)$/', (string) ($r['id'] ?? ''), $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return sprintf('%s-%02d', $prefix, $max + 1);
    }

    private function indexOf(array $list, string $id): ?int
    {
        foreach ($list as $i => $r) {
            if ((string) ($r['id'] ?? '') === $id) {
                return $i;
            }
        }

        return null;
    }

    private function checklistIndex(array $checklist, string $key): ?int
    {
        foreach ($checklist as $i => $it) {
            if ((string) ($it['key'] ?? '') === $key) {
                return $i;
            }
        }

        return null;
    }

    private function clamp(float $v): float
    {
        return max(0.0, min(1.0, $v));
    }
}
