<?php

namespace App\Domain\Guide;

use App\Domain\Guide\Models\GuideEntry;

/**
 * 检索：关键词（中文二元组 + 英文词的 BM25，标题 / 问法 / 关键词加权）与向量两路，按名次合并（RRF）。
 * 条目几百条，整表读进内存算，不需要单独的检索服务。一次请求内只读一遍库。
 */
class GuideRetriever
{
    private const WEIGHT = ['title' => 3.0, 'keywords' => 2.5, 'questions' => 2.0, 'summary' => 1.5, 'body' => 1.0];

    /** @var array<string, array{entry: GuideEntry, tf: array<string, float>, len: float}>|null */
    private ?array $index = null;

    /** @var array<string, int> */
    private array $df = [];

    private float $avg = 1.0;

    public function __construct(private readonly Embedder $embedder) {}

    /**
     * @param  list<string>  $queries  同一个意思的几种说法（原问题、改写、带上文的）
     * @return list<array{entry: GuideEntry, score: float, cosine: float|null}>
     */
    public function search(array $queries, int $limit = 8, ?string $module = null): array
    {
        $queries = array_values(array_unique(array_filter(array_map(static fn ($q): string => trim((string) $q), $queries))));
        $index = $this->index();
        if ($queries === [] || $index === []) {
            return [];
        }

        return $this->rank($queries, $this->embedder->embed($queries), $limit, $module);
    }

    /**
     * 几件不同的事分别查，每件取前几条再合并（一段需求里有很多件事，合在一起查会只剩最像的那件）。
     *
     * @param  list<string>  $queries
     * @return list<array{entry: GuideEntry, score: float, cosine: float|null}>
     */
    public function searchEach(array $queries, int $per = 3, int $limit = 20): array
    {
        $queries = array_values(array_unique(array_filter(array_map(static fn ($q): string => trim((string) $q), $queries))));
        if ($queries === [] || $this->index() === []) {
            return [];
        }
        $vectors = $this->embedder->embed($queries);
        $lists = [];
        foreach ($queries as $i => $q) {
            $lists[] = $this->rank([$q], isset($vectors[$i]) ? [$vectors[$i]] : null, $per);
        }
        $out = [];
        for ($r = 0; $r < $per; $r++) {
            foreach ($lists as $list) {
                if (isset($list[$r])) {
                    $out[$list[$r]['entry']->key] ??= $list[$r];
                }
            }
        }

        return array_slice(array_values($out), 0, $limit);
    }

    /**
     * @param  list<string>  $queries
     * @param  list<list<float>>|null  $vectors
     * @return list<array{entry: GuideEntry, score: float, cosine: float|null}>
     */
    private function rank(array $queries, ?array $vectors, int $limit, ?string $module = null): array
    {
        $index = $this->index();
        $fused = [];
        $cosine = [];
        foreach ($queries as $qi => $q) {
            $kw = [];
            $vec = [];
            $terms = array_count_values(self::tokens($q));
            foreach ($index as $key => $doc) {
                if ($module !== null && $doc['entry']->module !== $module) {
                    continue;
                }
                if (($s = $this->bm25($terms, $doc)) > 0) {
                    $kw[$key] = $s;
                }
                if (isset($vectors[$qi])) {
                    $best = null;
                    foreach ($doc['vectors'] ??= $this->index[$key]['vectors'] = Embedder::unpack($doc['entry']->vectors) as $v) {
                        $dot = 0.0;
                        foreach ($v as $i => $x) {
                            $dot += $x * ($vectors[$qi][$i] ?? 0.0);
                        }
                        $best = $best === null ? $dot : max($best, $dot);
                    }
                    if ($best !== null) {
                        $vec[$key] = $best;
                        $cosine[$key] = max($cosine[$key] ?? -1.0, $best);
                    }
                }
            }
            foreach ([[$kw, 1.0], [$vec, 1.2]] as [$list, $w]) {
                arsort($list);
                $rank = 0;
                foreach (array_slice($list, 0, 40, true) as $key => $_) {
                    $fused[$key] = ($fused[$key] ?? 0.0) + $w / (20 + $rank++);
                }
            }
        }
        arsort($fused);
        $out = [];
        foreach (array_slice($fused, 0, $limit, true) as $key => $score) {
            $out[] = ['entry' => $index[$key]['entry'], 'score' => round($score, 4), 'cosine' => isset($cosine[$key]) ? round($cosine[$key], 3) : null];
        }

        return $out;
    }

    /** @param list<string> $keys @return list<GuideEntry> */
    public function read(array $keys): array
    {
        $index = $this->index();

        return array_values(array_map(static fn (string $k): GuideEntry => $index[$k]['entry'], array_filter($keys, static fn ($k): bool => is_string($k) && isset($index[$k]))));
    }

    /**
     * 在用条目的目录（key｜标题｜支持程度），放进系统提示词。
     *
     * R3 降本：$modules 给了时只列这些模块的全目录，其余模块一行带过（「共 N 条，用 search_guide 查」）。
     * 全目录 600 多条约 1.3 万 token，是教程问答一问 30 点的大头；正文依据本来就来自检索结果和工具，不靠目录。
     *
     * @param  list<string>|null  $modules  null = 全部（老行为）
     */
    public function catalog(?array $modules = null): string
    {
        $mark = ['yes' => '支持', 'partial' => '部分', 'no' => '不支持'];
        $by = [];
        foreach ($this->index() as $key => $d) {
            $by[$d['entry']->module_label][] = $key.'｜'.$d['entry']->title.'｜'.$mark[$d['entry']->support];
        }
        $out = '';
        $folded = [];
        foreach ($by as $label => $lines) {
            if ($modules !== null && ! in_array($label, $modules, true)) {
                $folded[] = $label.'（'.count($lines).' 条）';

                continue;
            }
            $out .= "【{$label}】\n".implode("\n", $lines)."\n";
        }
        if ($folded !== []) {
            $out .= "【其余模块，目录略，要用时用 search_guide 查】\n".implode('、', $folded)."\n";
        }

        return $out;
    }

    public function count(): int
    {
        return count($this->index());
    }

    /** @return list<string> */
    public static function tokens(string $text): array
    {
        $text = mb_strtolower($text);
        $out = [];
        preg_match_all('/[a-z0-9]+|\p{Han}+/u', $text, $m);
        foreach ($m[0] as $seg) {
            if (preg_match('/^[a-z0-9]/', $seg) === 1) {
                $out[] = $seg;

                continue;
            }
            $chars = mb_str_split($seg);
            if (count($chars) === 1) {
                $out[] = $seg;
            }
            for ($i = 0, $n = count($chars) - 1; $i < $n; $i++) {
                $out[] = $chars[$i].$chars[$i + 1];
            }
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }
        $this->index = [];
        $total = 0.0;
        foreach (GuideEntry::query()->where('status', 'active')->orderBy('module')->orderBy('id')->get() as $e) {
            if ((bool) config('extensions.enabled', false)) {
                // 只换这次读出来的，不存回去；关掉开关就是原文
                $new = \App\Domain\Generation\ExtFacts::guide((string) $e->module, ['title' => $e->title] + (array) $e->payload);
                $e->title = (string) $new['title'];
                $e->payload = $new;
            }
            $p = (array) $e->payload;
            $join = static fn (string $k): string => implode(' ', array_filter((array) ($p[$k] ?? []), 'is_string'));
            $fields = ['title' => $e->title, 'keywords' => $join('keywords'), 'questions' => $join('questions'), 'summary' => (string) ($p['summary'] ?? ''),
                'body' => $join('can').' '.$join('cannot').' '.$join('steps').' '.$join('alternatives')];
            $tf = [];
            foreach ($fields as $f => $text) {
                foreach (self::tokens($text) as $t) {
                    $tf[$t] = ($tf[$t] ?? 0.0) + self::WEIGHT[$f];
                }
            }
            foreach (array_keys($tf) as $t) {
                $this->df[$t] = ($this->df[$t] ?? 0) + 1;
            }
            $len = array_sum($tf);
            $total += $len;
            $this->index[$e->key] = ['entry' => $e, 'tf' => $tf, 'len' => $len];
        }
        $this->avg = $this->index === [] ? 1.0 : max(1.0, $total / count($this->index));

        return $this->index;
    }

    /** @param array<string, int> $terms @param array<string, mixed> $doc */
    private function bm25(array $terms, array $doc): float
    {
        $n = count($this->index ?? []);
        $score = 0.0;
        foreach ($terms as $t => $_) {
            $t = (string) $t;
            $tf = $doc['tf'][$t] ?? 0.0;
            if ($tf <= 0) {
                continue;
            }
            $df = $this->df[$t] ?? 0;
            $score += log(1 + ($n - $df + 0.5) / ($df + 0.5)) * $tf * 2.2 / ($tf + 1.2 * (0.4 + 0.6 * $doc['len'] / $this->avg));
        }

        return $score;
    }
}
