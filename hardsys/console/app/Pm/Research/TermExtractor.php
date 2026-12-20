<?php

namespace App\Pm\Research;

use App\Llm\ChatRequest;
use App\Llm\LlmGateway;
use Throwable;

/**
 * 术语识别（方案 §3.1b 第 1 条）：正则兜底抓标准号，再用 quick 模型补法规 / 行业词 / 竞品 / 概念，每个术语一张研究卡。
 */
final class TermExtractor
{
    public const KINDS = ['standard', 'regulation', 'industry', 'competitor', 'concept'];

    /** 竞品矩阵至少要这么多家 */
    public const MIN_COMPETITORS = 3;

    public function __construct(private readonly LlmGateway $llm) {}

    /**
     * 竞品补充：主抽取给的竞品不够时再问一次 quick 模型，只要产品 / 厂商名。
     *
     * @param  list<array{term:string, kind:string, why:string}>  $cards
     * @return list<string>
     */
    private function moreCompetitors(string $brief, string $domain, array $cards, int $need, array $ctx): array
    {
        $have = array_map(fn (array $c): string => $c['term'], array_filter($cards, fn (array $c): bool => $c['kind'] === 'competitor'));
        $system = '你是资深行业分析师。根据用户要做的系统类型，列出该类系统在国内市场上的主流产品 / 厂商名（国内优先，可含 1~2 个国际品牌），严格输出 JSON：{"competitors":["产品或厂商名"]}。'
            .'只要名字，不要解释；不要放企业名（用户自己的公司）、人名、地名；不要和「已有」重复。';
        $user = "领域猜测：{$domain}\n用户需求：\n{$brief}\n已有：".($have === [] ? '（无）' : implode('、', $have))."\n还需要：{$need} 个";
        try {
            $resp = $this->llm->chat('quick', ChatRequest::prompt($user, $system)->with(['jsonMode' => true, 'maxTokens' => 400]), 'primary', $ctx + ['step' => 'terms.competitors']);
            $names = [];
            $haveLower = array_map('mb_strtolower', $have);
            foreach ((array) (($resp->json() ?? [])['competitors'] ?? []) as $n) {
                $n = trim((string) $n);
                if ($n !== '' && mb_strlen($n) <= 40 && ! in_array(mb_strtolower($n), $haveLower, true)) {
                    $names[] = $n;
                }
            }

            return array_slice($names, 0, $need);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return list<array{term:string, kind:string, why:string}>
     */
    public function extract(string $brief, string $domain, array $ctx = []): array
    {
        $cards = [];
        $seen = [];
        foreach ($this->standardNumbers($brief) as $no) {
            $cards[] = ['term' => $no, 'kind' => 'standard', 'why' => '用户原话里提到的标准号'];
            $seen[mb_strtolower($no)] = true;
        }
        if (preg_match_all('/《([^》]{2,30})》/u', $brief, $m)) {
            foreach ($m[1] as $law) {
                $k = mb_strtolower($law);
                if (! isset($seen[$k])) {
                    $cards[] = ['term' => $law, 'kind' => 'regulation', 'why' => '用户原话里提到的法规 / 文件'];
                    $seen[$k] = true;
                }
            }
        }

        $system = '你是资深行业分析师。从用户的一句话需求里抽出需要联网研究的术语，严格输出 JSON：{"terms":[{"term":"","kind":"standard|regulation|industry|competitor|concept","why":""}],"industry":"","system_type":""}。'
            .'规则：standard 只放标准号（GB/T、AQ、JGJ、ISO 等）；regulation 放法律法规 / 部门规章；industry 放系统类型词（如 EHS、ERP、MES）；competitor 放该类系统的主流产品 / 厂商（3~6 个，国内优先，用户没说也要补，这是研究竞品用的）；concept 放会影响功能设计的专业概念（如「双重预防机制」「风险四色图」）。'
            .'不要放企业名、人名、地名。总数不超过 12 个。';
        $user = "领域猜测：{$domain}\n用户需求：\n{$brief}";
        try {
            $resp = $this->llm->chat('quick', ChatRequest::prompt($user, $system)->with(['jsonMode' => true, 'maxTokens' => 1500]), 'primary', $ctx + ['step' => 'terms']);
            $j = $resp->json() ?? [];
            foreach ((array) ($j['terms'] ?? []) as $t) {
                if (! is_array($t)) {
                    continue;
                }
                $term = trim((string) ($t['term'] ?? ''));
                $kind = (string) ($t['kind'] ?? 'concept');
                if ($term === '' || mb_strlen($term) > 60 || ! in_array($kind, self::KINDS, true)) {
                    continue;
                }
                if ($kind === 'standard') {
                    $std = $this->standardNumbers($term);
                    $term = $std[0] ?? $term;
                    // 同一标准号只留一张卡：用户写「GB/T 33000」、模型补成「GB/T 33000-2016」→ 用带年份的那个
                    $base = self::baseNumber($term);
                    foreach ($cards as $i => $c) {
                        if ($c['kind'] === 'standard' && self::baseNumber($c['term']) === $base) {
                            if (mb_strlen($term) > mb_strlen($c['term'])) {
                                $cards[$i]['term'] = $term;
                            }

                            continue 2;
                        }
                    }
                }
                $k = mb_strtolower($term);
                if (isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $cards[] = ['term' => $term, 'kind' => $kind, 'why' => mb_substr((string) ($t['why'] ?? ''), 0, 200)];
            }
        } catch (Throwable) {
            // 模型抽取失败：只用正则结果 + 一个领域总卡
        }
        // 竞品不足 3 家就补一轮：竞品矩阵要 ≥3 家才有比较意义（第 2 批验收项 1）
        $competitors = count(array_filter($cards, fn (array $c): bool => $c['kind'] === 'competitor'));
        if ($competitors < self::MIN_COMPETITORS) {
            foreach ($this->moreCompetitors($brief, $domain, $cards, self::MIN_COMPETITORS + 1 - $competitors, $ctx) as $name) {
                $k = mb_strtolower($name);
                if (isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $cards[] = ['term' => $name, 'kind' => 'competitor', 'why' => '同类系统的主流产品，用于竞品功能矩阵'];
            }
        }
        if (! array_filter($cards, fn (array $c): bool => $c['kind'] === 'industry')) {
            $cards[] = ['term' => match ($domain) {
                'safety' => '企业安全生产管理系统（EHS / 双重预防）',
                'erp' => 'ERP 系统',
                default => mb_substr($brief, 0, 40),
            }, 'kind' => 'industry', 'why' => '系统类型本身的行业做法'];
        }

        return array_slice($cards, 0, 14);
    }

    /** 去掉年份的标准号（GB/T 33000-2016 → gb/t 33000），用于同号去重。 */
    public static function baseNumber(string $term): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s*[-:—–]\s*\d{4}$/u', '', $term)));
    }

    /** @return list<string> 归一化后的标准号（GB/T 33000-2016 这种写法） */
    public function standardNumbers(string $text): array
    {
        $out = [];
        if (preg_match_all('/\b((?:GB|GBZ|AQ|JGJ|JTG|DL|SY|HG|JB|YB|QB|SH|TB|CJJ|NB|YS|MT|SL|LY|NY|WS|SN|HJ|DB\d{2})\s*(?:\/\s*[TZ])?)\s*[-—]?\s*(\d{3,6})(?:\.\d{1,3})?(?:\s*[-—–]\s*(\d{4}))?/iu', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $prefix = strtoupper(preg_replace('/\s+/', '', $hit[1]));
                $no = $prefix.' '.$hit[2].(isset($hit[3]) && $hit[3] !== '' ? '-'.$hit[3] : '');
                $out[$no] = true;
            }
        }
        if (preg_match_all('/\bISO\s*(?:\/\s*IEC\s*)?(\d{4,5})(?:[-:]\s*(\d{4}))?/iu', $text, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                $out['ISO '.$hit[1].(isset($hit[2]) && $hit[2] !== '' ? ':'.$hit[2] : '')] = true;
            }
        }

        return array_keys($out);
    }
}
