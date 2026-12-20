<?php

namespace App\Evals;

use App\Llm\ChatResponse;
use App\Proto\ProtoFiles;
use App\Proto\ProtoLint;

/**
 * 评测用例的程序化打分（方案 §8.4 的第一层：能自动判的先自动判，人工 / 模型评审在后续批次加）。
 * expect 支持：contains[]、not_contains[]、regex[]、json_keys[]、json_path{path: value}、max_chars、min_chars，
 * 以及第 2 批加的：
 *   coverage_groups[[同义词…]…]  每组任一词命中算覆盖 → 覆盖率（挖需求「必问点」、研究「条款召回」）
 *   forbidden_groups[[…]…]       每组任一词出现算违规 → 1 − 违规率（「能查到的别问客户」）
 *   min_items{path, n}           JSON 路径下数组长度 ≥ n
 *   items_have{path, keys[]}     JSON 路径下每个元素都带这些非空字段（每问必须有 why）
 *   quotes_in_source{path}       JSON 路径下的引用原文必须真在 case.source 里 → 引用准确率（反幻觉）
 *   refs_allowed{pattern, allowed[]} 文本里按正则抓到的编号都必须在 allowed 内 → 需求编号真实率
 * 返回 0~1 分与各项明细。
 */
final class CaseScorer
{
    /**
     * @param  array<string, mixed>  $case  整个用例（quotes_in_source 要读 case.source）
     * @return array{score: float, metrics: array<string, mixed>}
     */
    public function score(array $expect, ChatResponse $resp, array $case = []): array
    {
        $text = $resp->content;
        $metrics = [];
        $parts = [];

        // text_path：文本类检查（contains / regex / coverage / refs）改看 JSON 里某个字段（如计划书的 markdown），避免 \u 转义干扰
        if (isset($expect['text_path'])) {
            $j = $resp->json();
            $v = $j !== null ? data_get($j, (string) $expect['text_path']) : null;
            if (is_string($v) && $v !== '') {
                $text = $v;
            } else {
                $metrics['text_path_missing'] = true;
                $parts[] = 0.0;
            }
        }

        if (isset($expect['coverage_groups'])) {
            $groups = (array) $expect['coverage_groups'];
            $hit = 0;
            $missed = [];
            foreach ($groups as $g) {
                $ok = false;
                foreach ((array) $g as $kw) {
                    if (mb_stripos($text, (string) $kw) !== false) {
                        $ok = true;
                        break;
                    }
                }
                $ok ? $hit++ : $missed[] = (string) ((array) $g)[0];
            }
            $parts[] = $groups ? $hit / count($groups) : 1.0;
            $metrics['coverage'] = "{$hit}/".count($groups);
            if ($missed !== []) {
                $metrics['missed'] = array_slice($missed, 0, 6);
            }
        }
        if (isset($expect['forbidden_groups'])) {
            $groups = (array) $expect['forbidden_groups'];
            $bad = 0;
            foreach ($groups as $g) {
                foreach ((array) $g as $kw) {
                    if (mb_stripos($text, (string) $kw) !== false) {
                        $bad++;
                        break;
                    }
                }
            }
            $parts[] = $groups ? 1 - $bad / count($groups) : 1.0;
            $metrics['forbidden_violations'] = $bad;
        }
        if (isset($expect['min_items']) || isset($expect['items_have']) || isset($expect['quotes_in_source'])) {
            $json = $resp->json();
            $metrics['json_valid'] = $json !== null;
            if ($json === null) {
                $parts[] = 0.0;
            } else {
                if (isset($expect['min_items'])) {
                    $arr = (array) data_get($json, (string) $expect['min_items']['path'], []);
                    $n = (int) ($expect['min_items']['n'] ?? 1);
                    $parts[] = count($arr) >= $n ? 1.0 : min(1.0, count($arr) / max(1, $n));
                    $metrics['items'] = count($arr).'/'.$n;
                }
                if (isset($expect['items_have'])) {
                    $arr = array_values((array) data_get($json, (string) $expect['items_have']['path'], []));
                    $keys = (array) ($expect['items_have']['keys'] ?? []);
                    $ok = 0;
                    foreach ($arr as $it) {
                        $good = is_array($it);
                        foreach ($keys as $k) {
                            if (! $good || trim((string) (is_scalar($it[$k] ?? null) ? $it[$k] : json_encode($it[$k] ?? ''))) === '' || ($it[$k] ?? null) === null) {
                                $good = false;
                            }
                        }
                        $ok += $good ? 1 : 0;
                    }
                    $parts[] = $arr ? $ok / count($arr) : 0.0;
                    $metrics['items_have'] = "{$ok}/".count($arr);
                }
                if (isset($expect['quotes_in_source'])) {
                    $src = self::normalize((string) ($case['source'] ?? ''));
                    $quotes = array_values(array_filter((array) data_get($json, (string) $expect['quotes_in_source']['path'], []), 'is_string'));
                    $in = 0;
                    foreach ($quotes as $q) {
                        $nq = self::normalize($q);
                        if ($nq !== '' && mb_strlen($nq) >= 6 && str_contains($src, $nq)) {
                            $in++;
                        }
                    }
                    $parts[] = $quotes ? $in / count($quotes) : 0.0;
                    $metrics['quotes_in_source'] = "{$in}/".count($quotes);
                }
            }
        }
        if (isset($expect['refs_allowed'])) {
            $allowed = array_flip(array_map('strval', (array) ($expect['refs_allowed']['allowed'] ?? [])));
            preg_match_all((string) $expect['refs_allowed']['pattern'], $text, $m);
            $refs = array_values(array_unique($m[1] ?? []));
            $good = count(array_filter($refs, fn (string $r): bool => isset($allowed[$r])));
            $parts[] = $refs ? $good / count($refs) : 0.0;
            $metrics['refs_valid'] = "{$good}/".count($refs);
        }

        if (isset($expect['contains'])) {
            $hits = 0;
            $list = (array) $expect['contains'];
            foreach ($list as $needle) {
                if (mb_stripos($text, (string) $needle) !== false) {
                    $hits++;
                }
            }
            $parts[] = $list ? $hits / count($list) : 1.0;
            $metrics['contains'] = "{$hits}/".count($list);
        }
        if (isset($expect['not_contains'])) {
            $bad = 0;
            $list = (array) $expect['not_contains'];
            foreach ($list as $needle) {
                if (mb_stripos($text, (string) $needle) !== false) {
                    $bad++;
                }
            }
            $parts[] = $list ? 1 - $bad / count($list) : 1.0;
            $metrics['not_contains_violations'] = $bad;
        }
        if (isset($expect['regex'])) {
            $hits = 0;
            $list = (array) $expect['regex'];
            foreach ($list as $re) {
                if (@preg_match((string) $re, $text) === 1) {
                    $hits++;
                }
            }
            $parts[] = $list ? $hits / count($list) : 1.0;
            $metrics['regex'] = "{$hits}/".count($list);
        }
        if (isset($expect['json_keys']) || isset($expect['json_path'])) {
            $json = $resp->json();
            $metrics['json_valid'] = $json !== null;
            if ($json === null) {
                $parts[] = 0.0;
            } else {
                if (isset($expect['json_keys'])) {
                    $list = (array) $expect['json_keys'];
                    $hits = count(array_filter($list, fn ($k) => array_key_exists((string) $k, $json)));
                    $parts[] = $list ? $hits / count($list) : 1.0;
                    $metrics['json_keys'] = "{$hits}/".count($list);
                }
                if (isset($expect['json_path'])) {
                    $hits = 0;
                    $total = 0;
                    foreach ((array) $expect['json_path'] as $path => $want) {
                        $total++;
                        if (data_get($json, (string) $path) == $want) {
                            $hits++;
                        }
                    }
                    $parts[] = $total ? $hits / $total : 1.0;
                    $metrics['json_path'] = "{$hits}/{$total}";
                }
            }
        }
        // 第 3 批：proto_lint{path} —— JSON 路径下的 files[{path,content}] 逐个过 ProtoLint + 路径白名单 → 干净文件占比
        if (isset($expect['proto_lint'])) {
            $json = $resp->json();
            $metrics['json_valid'] = $json !== null;
            $files = $json !== null ? array_values(array_filter((array) data_get($json, (string) $expect['proto_lint']['path'], []), 'is_array')) : [];
            $clean = 0;
            $problems = [];
            $hasPage = false;
            foreach ($files as $f) {
                $rel = ProtoFiles::clean((string) ($f['path'] ?? ''));
                if ($rel === null || ! ProtoFiles::modelMayWrite($rel)) {
                    $problems[] = 'path:'.($f['path'] ?? '');

                    continue;
                }
                $isPage = str_starts_with($rel, 'src/pages/');
                $hasPage = $hasPage || $isPage;
                $errs = (new ProtoLint)->checkContent($rel, (string) ($f['content'] ?? ''), $isPage);
                if ($errs === []) {
                    $clean++;
                } else {
                    $problems[] = $rel.':'.implode(',', array_unique(array_column($errs, 'rule')));
                }
            }
            $parts[] = $files === [] || ! $hasPage ? 0.0 : $clean / count($files);
            $metrics['proto_lint'] = "{$clean}/".count($files);
            if ($problems !== []) {
                $metrics['proto_problems'] = array_slice($problems, 0, 6);
            }
        }
        $len = mb_strlen($text);
        $metrics['chars'] = $len;
        if (isset($expect['max_chars'])) {
            $parts[] = $len <= (int) $expect['max_chars'] ? 1.0 : 0.0;
        }
        if (isset($expect['min_chars'])) {
            $parts[] = $len >= (int) $expect['min_chars'] ? 1.0 : 0.0;
        }

        $score = $parts === [] ? 1.0 : array_sum($parts) / count($parts);

        return ['score' => round($score, 3), 'metrics' => $metrics];
    }

    /** 引用比对用的归一化：去空白、全半角标点统一。 */
    public static function normalize(string $s): string
    {
        $s = preg_replace('/\s+/u', '', $s) ?? $s;

        return strtr($s, ['，' => ',', '。' => '.', '；' => ';', '：' => ':', '（' => '(', '）' => ')', '“' => '"', '”' => '"', '、' => ',']);
    }
}
