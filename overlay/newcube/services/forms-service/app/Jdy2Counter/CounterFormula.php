<?php

namespace App\Jdy2Counter;

use App\Jdy2Formula\FieldTree;
use App\Jdy2Formula\FormulaChecker;
use App\Jdy2Formula\FormulaRefresh;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 overlay 新增文件：数量（或条件）用的是公式字段时，保存前由服务端算好，页面交来的不算数。
 * 平台的公式核对现在多半只记日志，不能靠它；这里只管「有规则、而且规则用到了公式」的表单，别的表单不碰。
 * 服务端算不了的（随机数、用到选择数据的……）不让存：不能拿一个核对不了的数去扣库存。
 */
final class CounterFormula
{
    /**
     * @param  list<array{id: int, version: int, config: array<string, mixed>}>  $rules
     * @return list<string> 规则用到的公式字段编号
     */
    public static function used(array $rules, array $schema): array
    {
        $ids = [];
        foreach ($rules as $r) {
            foreach ([...(array) ($r['config']['where'] ?? []), ...array_column((array) $r['config']['lines'], 'amount')] as $x) {
                isset($x['id']) && $ids[(string) $x['id']] = true;
            }
        }
        $out = [];
        foreach ($ids === [] ? [] : (new FieldTree($schema))->byId as $n) {
            isset($ids[(string) $n->id]) && ($n->isFormula() || ($n->mode === 'formula' && $n->defaultFormula !== '')) && $out[] = (string) $n->id;
        }

        return $out;
    }

    /**
     * @param  list<string>  $used
     * @param  bool  $first  新建、草稿转提交：整张重算；修改：只重算受影响的，没受影响的保持库里的
     * @return array{0: array<string, mixed>|null, 1: array<string|int, mixed>|null} 这次要存的
     */
    public static function settle(array $schema, array $used, bool $first, array $storedRoot, array $storedSubs, ?array $root, ?array $subs): array
    {
        try {
            return $first ? self::whole($schema, $used, $storedRoot, $storedSubs, $root, $subs) : self::touched($schema, $used, $storedRoot, $storedSubs, $root, $subs);
        } catch (CounterRejected $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('jdy2.counter.formula_failed', ['error' => get_class($e).': '.$e->getMessage(), 'at' => basename($e->getFile()).':'.$e->getLine()]);
            throw self::cannot('数量');
        }
    }

    private static function whole(array $schema, array $used, array $storedRoot, array $storedSubs, ?array $root, ?array $subs): array
    {
        $allRoot = array_merge($storedRoot, $root ?? []);
        $allSubs = array_replace($storedSubs, array_filter($subs ?? [], 'is_array'));
        $r = (new FormulaChecker($schema, self::zone(), microtime(true) * 1000, self::budget()))->create($allRoot, $allSubs);
        $tree = new FieldTree($schema);
        foreach ($used as $id) {
            $n = $tree->byId[$id];
            if (isset($r->unverified[$id])) {
                throw self::cannot($n->title());
            }
            if ($n->subform === null) {
                $root = self::copy($n->keys, $r->root ?? [], $allRoot, $root ?? []);

                continue;
            }
            $key = FieldTree::keyIn($n->subform, $allSubs);
            foreach ($key === null ? [] : $allSubs[$key] as $i => $row) {
                $new = is_array($row) ? self::copy($n->keys, $r->subforms[$key][$i], $row, $row) : $row;
                if ($new !== $row) {
                    $subs[$key] ??= $allSubs[$key];
                    $subs[$key][$i] = self::copy($n->keys, $r->subforms[$key][$i], $row, $subs[$key][$i]);
                }
            }
        }

        return [$root, $subs];
    }

    /** 这个字段服务端算出来的和交来的不一样，换成服务端的 */
    private static function copy(array $keys, array $new, array $given, array $to): array
    {
        foreach ($keys as $k) {
            if (array_key_exists($k, $new)) {
                (! array_key_exists($k, $given) || $given[$k] !== $new[$k]) && $to[$k] = $new[$k];
            } elseif (array_key_exists($k, $given)) {
                $to[$k] = null;   // 现在不显示的，不该有值
            }
        }

        return $to;
    }

    private static function touched(array $schema, array $used, array $storedRoot, array $storedSubs, ?array $root, ?array $subs): array
    {
        $r = new FormulaRefresh($schema, self::zone(), microtime(true) * 1000, self::budget(), $used);
        [$root, $subs] = $r->apply($storedRoot, $storedSubs, $root, $subs);
        foreach ($used as $id) {
            if (! in_array($r->skipped[$id] ?? 'no_result', ['no_result', 'linkage'], true)) {
                throw self::cannot((new FieldTree($schema))->byId[$id]->title());
            }
        }

        return [$root, $subs];
    }

    private static function cannot(string $title): CounterRejected
    {
        return new CounterRejected(CounterRejected::INVALID_AMOUNT, '「'.$title.'」的公式系统没有办法核对，不能用来自动加减，这张单没有保存。请联系管理员改公式或改规则');
    }

    private static function zone(): string
    {
        return (string) config('jdy2_formula.timezone', 'Asia/Shanghai') ?: 'Asia/Shanghai';
    }

    private static function budget(): float
    {
        return max(0.2, (float) config('jdy2_formula.budget_seconds', 3));
    }
}
