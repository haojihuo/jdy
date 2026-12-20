<?php

namespace App\Modules\Listing\Support;

/**
 * MB 说明：market-service 不依赖 jdy-tenant-kit（composer 里没有这个包），所以把 MK 的 Inventory\Fingerprint **逐字移植**过来
 * （算法号 minhash/128/crc32-m31/v1、系数种子、shingle 规则完全一致），保证 installer 算的指纹与这里算的可以互相比对；
 * installer 的 verify 报告里带了 fingerprint 时优先用它，没带才在这里按 inventory 现算。改算法必须两边一起改并换 ALGO。
 *
 * 结构指纹（G8 防倒卖查重，P6 A.2.2）：表单字段集合的 MinHash。
 *
 * 特征（shingle）= 「规范化字段标题 | 字段类型组」，外加表单名；按字段集合而不是正文比，伙伴改个名、挪个顺序、换个 code 躲不过。
 * 128 个哈希函数 h_i(x) = (a_i·crc32(x) + b_i) mod (2^31−1)，a_i / b_i 由固定种子导出（所有机器、所有版本结果一致，
 * 指纹可以存库长期比对）。估计相似度 = 两个签名逐位相等的比例（≈ Jaccard）。
 * bands：32 段 × 4 行的 LSH 桶键，market 存成索引行即可按桶找候选，不用两两比对全部商品。
 *
 * market（MB）用法：$fp = Fingerprint::of($inventory)；存 sig / bands；新版本提审时按 bands 找候选，
 * Fingerprint::similarity(a, b) ≥ 阈值（建议 0.8）转人审。
 */
final class Fingerprint
{
    public const K = 128;

    public const BANDS = 32;

    private const P = 2147483647;

    public const ALGO = 'minhash/128/crc32-m31/v1';

    /** @var list<array{0: int, 1: int}>|null */
    private static ?array $coef = null;

    /**
     * @param  array<string, mixed>  $inventory  InventoryBuilder::build() 的结果
     * @return array{algo: string, size: int, sig: list<int>, bands: list<string>}
     */
    public static function of(array $inventory): array
    {
        return self::ofShingles(self::shingles($inventory));
    }

    /** @return list<string> */
    public static function shingles(array $inventory): array
    {
        $set = [];
        foreach ((array) ($inventory['forms'] ?? []) as $f) {
            $name = self::norm((string) ($f['name'] ?? ''));
            if ($name !== '') {
                $set['form|'.$name] = true;
            }
            foreach ((array) ($f['fields'] ?? []) as $x) {
                $label = self::norm((string) ($x['label'] ?? ''));
                if ($label === '') {
                    continue;
                }
                $set[$label.'|'.self::typeGroup((string) ($x['type'] ?? ''))] = true;
            }
        }
        foreach ((array) ($inventory['dataflows'] ?? []) as $d) {
            foreach ((array) ($d['outputs'] ?? []) as $o) {
                $set['df|'.self::norm((string) $o)] = true;
            }
        }
        $out = array_keys($set);
        sort($out, SORT_STRING);

        return $out;
    }

    /**
     * @param  list<string>  $shingles
     * @return array{algo: string, size: int, sig: list<int>, bands: list<string>}
     */
    public static function ofShingles(array $shingles): array
    {
        $coef = self::coefficients();
        $sig = array_fill(0, self::K, self::P);
        foreach ($shingles as $s) {
            $x = crc32($s) % self::P;
            for ($i = 0; $i < self::K; $i++) {
                $h = ($coef[$i][0] * $x + $coef[$i][1]) % self::P;
                if ($h < $sig[$i]) {
                    $sig[$i] = $h;
                }
            }
        }
        $rows = intdiv(self::K, self::BANDS);
        $bands = [];
        for ($b = 0; $b < self::BANDS; $b++) {
            $bands[] = $b.':'.substr(hash('sha256', implode(',', array_slice($sig, $b * $rows, $rows))), 0, 16);
        }

        return ['algo' => self::ALGO, 'size' => count($shingles), 'sig' => $sig, 'bands' => $bands];
    }

    /** 估计 Jaccard 相似度（0..1）；任一方为空集返回 0 */
    public static function similarity(array $a, array $b): float
    {
        if (($a['size'] ?? 0) === 0 || ($b['size'] ?? 0) === 0 || ($a['algo'] ?? '') !== ($b['algo'] ?? '')) {
            return 0.0;
        }
        $eq = 0;
        for ($i = 0; $i < self::K; $i++) {
            if (($a['sig'][$i] ?? -1) === ($b['sig'][$i] ?? -2)) {
                $eq++;
            }
        }

        return $eq / self::K;
    }

    /** 精确 Jaccard（候选确认、人审页展示「重合字段」用） */
    public static function jaccard(array $shinglesA, array $shinglesB): float
    {
        $a = array_flip($shinglesA);
        $b = array_flip($shinglesB);
        $union = count($a + $b);

        return $union === 0 ? 0.0 : count(array_intersect_key($a, $b)) / $union;
    }

    /** 与 kit FieldMapper::norm 一致：去空白和标点、转小写 */
    public static function norm(string $s): string
    {
        return mb_strtolower((string) preg_replace('/[\s\p{P}]+/u', '', $s));
    }

    private static function typeGroup(string $type): string
    {
        $groups = [
            'text' => ['input_text', 'text', 'textarea', 'multi_text', 'rich_text', 'input_textarea'],
            'number' => ['number', 'currency', 'percent', 'input_number', 'money'],
            'choice' => ['radio', 'select', 'checkbox', 'multi_select'],
            'date' => ['date', 'datetime', 'date_time'],
            'member' => ['member', 'member_picker', 'members', 'member_multi', 'member_multi_picker'],
            'dept' => ['department', 'department_picker'],
            'file' => ['image', 'file', 'attachment', 'upload_image', 'upload_file'],
        ];
        foreach ($groups as $g => $types) {
            if (in_array($type, $types, true)) {
                return $g;
            }
        }

        return $type;
    }

    /** @return list<array{0: int, 1: int}> */
    private static function coefficients(): array
    {
        if (self::$coef === null) {
            self::$coef = [];
            for ($i = 0; $i < self::K; $i++) {
                $h = hash('sha256', 'jdy2-market-minhash-'.$i);
                $a = (hexdec(substr($h, 0, 7)) % (self::P - 1)) + 1;
                $b = hexdec(substr($h, 8, 7)) % self::P;
                self::$coef[] = [(int) $a, (int) $b];
            }
        }

        return self::$coef;
    }
}
