<?php

namespace App\Pm\Research;

/**
 * 搜索词不带客户数据（方案 §3.1b 安全条）：把企业名、成员姓名、部门名、手机号 / 邮箱 / 身份证样式一律剔除。
 * 公开术语（标准号、行业词、竞品名）照常放行。
 */
final class QueryScrubber
{
    /** @var list<string> */
    private array $secrets = [];

    /** @param list<string> $names 企业名 / 人名 / 部门名 */
    public function __construct(array $names = [])
    {
        foreach ($names as $n) {
            $n = trim((string) $n);
            // 太短的词（≤1 字）剔除会误伤，跳过
            if (mb_strlen($n) >= 2) {
                $this->secrets[] = $n;
            }
        }
        usort($this->secrets, fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
    }

    /** @return array{query: string, scrubbed: bool} */
    public function scrub(string $query): array
    {
        $orig = $query;
        foreach ($this->secrets as $s) {
            $query = str_ireplace($s, ' ', $query);
        }
        $query = preg_replace('/\b1[3-9]\d{9}\b/', ' ', $query) ?? $query;                    // 手机号
        $query = preg_replace('/[\w.+-]+@[\w-]+\.[\w.]+/u', ' ', $query) ?? $query;             // 邮箱
        $query = preg_replace('/\b\d{17}[\dXx]\b/', ' ', $query) ?? $query;                    // 身份证
        $query = preg_replace('/\b\d{12,20}\b/', ' ', $query) ?? $query;                       // 长数字串（单号 / 卡号）
        $query = trim(preg_replace('/\s{2,}/u', ' ', $query) ?? $query);

        return ['query' => $query, 'scrubbed' => $query !== trim($orig)];
    }

    /** @return list<string> */
    public function secrets(): array
    {
        return $this->secrets;
    }
}
