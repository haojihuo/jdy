<?php

namespace App\Jdy2Counter;

use Illuminate\Support\Facades\DB;

/** jdy2 overlay 新增文件：账平不平。只读，列出对不上的；空数组 = 全平。 */
final class CounterAudit
{
    /**
     * 每张单按现在的内容应该算多少，和已经算了的比。单子内容被绕过服务直接改过，这里才看得出来。
     *
     * @param  \Closure(string): ?array  $record
     * @param  \Closure(string): array  $lines
     * @return list<array{0: string, 1: string}> 单据编号、哪里不对
     */
    public static function documents(int $companyId, string $conn, object $rule, \Closure $record, \Closure $lines): array
    {
        $book = app(CounterBook::class);
        $out = [];
        $docs = DB::connection($conn)->table(CounterTables::DOCS)->where(['system_id' => $rule->system_id, 'column_id' => $rule->column_id, 'state' => 'settled'])->orderByDesc('id')->limit(2000)->get();
        foreach ($docs as $d) {
            $id = (string) $d->record_id;
            $main = $record($id);
            $want = [];
            if ($main !== null && ($main['status'] ?? '') === 'submitted') {
                try {
                    [$rules, $fields] = $book->load($conn, (array) json_decode((string) ($d->locks ?? '[]'), true));
                    $want = CounterCalc::run($rules, $fields, $id, (array) ($main['root_values'] ?? []), $lines($id))['amounts'];
                } catch (CounterRejected $e) {
                    $out[] = [$id, '这张单现在的内容算不出数量：'.$e->getMessage()];

                    continue;
                }
            }
            if (CounterBook::net($want, $book->counted($conn, (int) $d->id)) !== []) {
                $out[] = [$id, '这张单现在的内容和已经加减的数量对不上，请打开重新保存一次'];
            }
        }

        return $out;
    }

    /** @return list<string> */
    public static function check(string $conn): array
    {
        $db = DB::connection($conn);
        [$b, $l, $a, $d] = [CounterTables::BALANCES, CounterTables::LEDGER, CounterTables::AMOUNTS, CounterTables::DOCS];
        $bad = [];
        foreach ($db->select("SELECT b.id, b.value, COALESCE(SUM(l.delta), 0) s, COUNT(l.id) n, b.seq FROM {$b} b LEFT JOIN {$l} l ON l.balance_id = b.id GROUP BY b.id, b.value, b.seq HAVING b.value <> s OR n <> b.seq") as $r) {
            $bad[] = "余额 {$r->id}：现在 {$r->value}，流水合计 {$r->s}，流水 {$r->n} 条、序号到 {$r->seq}";
        }
        foreach ($db->select("SELECT x.doc_id, x.rule_id, x.balance_id, SUM(x.v) s FROM (SELECT doc_id, rule_id, balance_id, counted v FROM {$a} UNION ALL SELECT doc_id, rule_id, balance_id, -delta FROM {$l} WHERE doc_id > 0) x GROUP BY x.doc_id, x.rule_id, x.balance_id HAVING s <> 0") as $r) {
            $bad[] = "单据 {$r->doc_id} 规则 {$r->rule_id} 余额 {$r->balance_id}：已计和流水差 {$r->s}";
        }
        // 占住的 = 还没落账的单子计划里写的
        $holds = [];
        foreach ($db->table($d)->whereIn('state', ['pending', 'review'])->pluck('plan') as $p) {
            foreach ((array) (json_decode((string) $p, true)['holds'] ?? []) as $id => [$out, $in]) {
                $holds[$id] = [Dec::add($holds[$id][0] ?? '0', $out), Dec::add($holds[$id][1] ?? '0', $in)];
            }
        }
        foreach ($db->table($b)->get(['id', 'hold_out', 'hold_in']) as $r) {
            if (Dec::cmp((string) $r->hold_out, $holds[$r->id][0] ?? '0') !== 0 || Dec::cmp((string) $r->hold_in, $holds[$r->id][1] ?? '0') !== 0) {
                $bad[] = "余额 {$r->id}：占住 {$r->hold_out}/{$r->hold_in}，和没落账的单子对不上";
            }
        }

        return $bad;
    }
}
