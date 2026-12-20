<?php

namespace App\Billing\Partner;

use App\Billing\Catalog;
use App\Billing\Support\BillingException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 权益加成层（product/13 H5；合并算法见 P1 §3.4）。
 *
 * 加成按「企业 + 来源 + 来源编号」整组 upsert（PUT /internal/billing/grants），每个计量项一行：{mode, value}，可带 valid_until。
 * 合并只对「非豁免」企业做（平台 / 身份桥 / INTERNAL 一律 -1 不变）：
 *
 *   E   = 企业版本配额（缺省 0）
 *   有 OVERRIDE → 取所有 OVERRIDE 中最宽松的（-1 最宽松；反向项取最小）
 *   否则每种方式各算一个候选，再和 E 一起取最宽松的：
 *     ADD  P = 各来源最大值（有 -1 则 -1）；E 或 P 为 -1 → -1，否则 E + P
 *     MAX  有 -1 → -1，否则 max(E, 各来源)
 *     MIN  min(E, 各来源)，-1 视为不限、忽略（反向 CAP 用，越小越宽松）
 *     OR   E ≥ 1 或任一来源 ≥ 1 → 1（功能开关）
 *   多个来源之间一律「取大」（D5：多身份之间取最大不相加）。
 */
class GrantService
{
    public const MODES = ['ADD', 'MAX', 'MIN', 'OVERRIDE', 'OR'];

    public function __construct(private readonly Catalog $catalog) {}

    /**
     * 生效中的加成，按计量项分组。
     *
     * @return array<string, list<array{source:string, source_ref:string, mode:string, value:int, valid_until:?string}>>
     */
    public function activeFor(int $companyId): array
    {
        $rows = DB::table('entitlement_grants')->where('company_id', $companyId)
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>', now()))
            ->orderBy('id')->get();
        $out = [];
        foreach ($rows as $r) {
            $out[$r->meter_key][] = [
                'source' => $r->source, 'source_ref' => $r->source_ref, 'mode' => $r->mode, 'value' => (int) $r->value,
                'valid_until' => $r->valid_until ? Carbon::parse($r->valid_until)->toIso8601String() : null,
            ];
        }

        return $out;
    }

    /**
     * 合并一个计量项。
     *
     * @param  list<array{mode:string, value:int}>  $grants
     */
    public static function merge(int $edition, array $grants, bool $reverse = false): int
    {
        if ($grants === []) {
            return $edition;
        }
        $byMode = [];
        foreach ($grants as $g) {
            $byMode[strtoupper((string) $g['mode'])][] = (int) $g['value'];
        }
        if (isset($byMode['OVERRIDE'])) {
            return self::loosest($byMode['OVERRIDE'], $reverse);
        }
        $candidates = [$edition];
        if (isset($byMode['ADD'])) {
            $p = in_array(-1, $byMode['ADD'], true) ? -1 : max($byMode['ADD']);
            $candidates[] = ($edition === -1 || $p === -1) ? -1 : $edition + max(0, $p);
        }
        if (isset($byMode['MAX'])) {
            $candidates[] = ($edition === -1 || in_array(-1, $byMode['MAX'], true)) ? -1 : max($edition, ...$byMode['MAX']);
        }
        if (isset($byMode['MIN'])) {
            $vals = array_values(array_filter($byMode['MIN'], static fn ($v) => $v !== -1));
            $candidates[] = ($edition === -1) ? -1 : ($vals === [] ? $edition : min($edition, ...$vals));
        }
        if (isset($byMode['OR'])) {
            $on = $edition === -1 || $edition >= 1;
            foreach ($byMode['OR'] as $v) {
                $on = $on || $v === -1 || $v >= 1;
            }
            $candidates[] = $on ? max(1, $edition === -1 ? 1 : $edition) : $edition;
        }

        return self::loosest($candidates, $reverse);
    }

    /** -1 最宽松；正向取大、反向取小 @param list<int> $values */
    private static function loosest(array $values, bool $reverse): int
    {
        if (in_array(-1, $values, true)) {
            return -1;
        }

        return $reverse ? min($values) : max($values);
    }

    /**
     * 整组覆盖（键 = 企业 + 来源 + 来源编号）。items 里没有的计量项删掉。
     *
     * @param  array<string, array{value:int|bool, mode?:string}>  $items
     * @return list<array<string, mixed>>
     */
    public function put(int $companyId, string $source, string $sourceRef, array $items, ?string $validUntil, int $operator): array
    {
        $source = strtoupper($source);
        $rows = [];
        foreach ($items as $meter => $it) {
            $m = $this->catalog->meterOrFail((string) $meter);
            $mode = strtoupper((string) ($it['mode'] ?? ($m->type === 'FEATURE' ? 'OR' : 'ADD')));
            if (! in_array($mode, self::MODES, true)) {
                throw BillingException::invalid('INVALID_GRANT_MODE', '合并方式只能是 ADD / MAX / MIN / OVERRIDE / OR', ['meter' => $m->key]);
            }
            $value = is_bool($it['value'] ?? null) ? (int) $it['value'] : (int) ($it['value'] ?? 0);
            if ($value < -1) {
                throw BillingException::invalid('INVALID_GRANT_VALUE', '加成值不能小于 -1', ['meter' => $m->key]);
            }
            if ($value > \App\Billing\Support\Limits::MAX_QTY) {
                throw BillingException::invalid('INVALID_GRANT_VALUE', '加成值过大', ['meter' => $m->key, 'max' => \App\Billing\Support\Limits::MAX_QTY]);
            }
            $rows[$m->key] = ['mode' => $mode, 'value' => $value];
        }
        $until = $validUntil !== null && $validUntil !== '' ? Carbon::parse($validUntil) : null;
        \App\Billing\Support\Limits::date($until);
        DB::transaction(function () use ($companyId, $source, $sourceRef, $rows, $until, $operator): void {
            $q = DB::table('entitlement_grants')->where('company_id', $companyId)->where('source', $source)->where('source_ref', $sourceRef);
            (clone $q)->whereNotIn('meter_key', array_keys($rows) ?: ['__none__'])->delete();
            foreach ($rows as $meter => $r) {
                DB::table('entitlement_grants')->upsert([[
                    'company_id' => $companyId, 'source' => $source, 'source_ref' => $sourceRef, 'meter_key' => $meter,
                    'mode' => $r['mode'], 'value' => $r['value'], 'valid_until' => $until, 'updated_by' => $operator,
                    'created_at' => now(), 'updated_at' => now(),
                ]], ['company_id', 'source', 'source_ref', 'meter_key'], ['mode', 'value', 'valid_until', 'updated_by', 'updated_at']);
            }
        });

        return $this->list($companyId, $source, $sourceRef);
    }

    public function delete(int $companyId, string $source, string $sourceRef): int
    {
        return DB::table('entitlement_grants')->where('company_id', $companyId)->where('source', strtoupper($source))->where('source_ref', $sourceRef)->delete();
    }

    /** @return list<array<string, mixed>> */
    public function list(int $companyId, ?string $source = null, ?string $sourceRef = null): array
    {
        $q = DB::table('entitlement_grants')->where('company_id', $companyId);
        if ($source !== null) {
            $q->where('source', strtoupper($source));
        }
        if ($sourceRef !== null) {
            $q->where('source_ref', $sourceRef);
        }

        return $q->orderBy('id')->get()->map(fn ($r) => [
            'meter' => $r->meter_key, 'source' => $r->source, 'source_ref' => $r->source_ref, 'mode' => $r->mode, 'value' => (int) $r->value,
            'valid_until' => $r->valid_until ? Carbon::parse($r->valid_until)->toIso8601String() : null,
        ])->all();
    }
}
