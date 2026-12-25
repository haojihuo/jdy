<?php

namespace App\Jdy2Counter;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** jdy2 overlay 新增文件：跨表加减的 7 张表。建在各企业库，第一次建规则时才建；只加不改。 */
final class CounterTables
{
    public const RULES = 'jdy2_counter_rules';

    public const VERSIONS = 'jdy2_counter_rule_versions';

    public const FIELDS = 'jdy2_counter_fields';

    public const BALANCES = 'jdy2_counter_balances';

    public const DOCS = 'jdy2_counter_docs';

    public const AMOUNTS = 'jdy2_counter_amounts';

    public const LEDGER = 'jdy2_counter_ledger';

    public static function missing(QueryException $e): bool
    {
        return (string) $e->getCode() === '42S02';
    }

    /** 没建过表就是没用过：按 $none 算 */
    public static function orNone(\Closure $read, mixed $none): mixed
    {
        try {
            return $read();
        } catch (QueryException $e) {
            if (self::missing($e)) {
                return $none;
            }
            throw $e;
        }
    }

    public static function ensure(string $conn): void
    {
        $s = Schema::connection($conn);
        foreach (self::definitions() as $name => $make) {
            if ($s->hasTable($name)) {
                continue;
            }
            try {
                $s->create($name, $make);
            } catch (QueryException $e) {
                if (! $s->hasTable($name)) {   // 两个人同时第一次建：另一个已经建好就行
                    throw $e;
                }
            }
        }
    }

    /** @return array<string, \Closure> */
    private static function definitions(): array
    {
        return [
            // status：draft 没启用过 / enabled / disabled / opening 正在确认起点 / broken 坏了，来源表单暂停提交
            self::RULES => static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('system_id');
                $t->unsignedBigInteger('column_id');
                $t->string('name', 100);
                $t->string('status', 16)->default('draft');
                $t->unsignedInteger('version')->default(1);
                $t->unsignedBigInteger('created_by')->default(0);
                $t->unsignedBigInteger('updated_by')->default(0);
                $t->timestamps();
                $t->index(['system_id', 'column_id'], 'jdy2_counter_rules_src');
            },
            self::VERSIONS => static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('rule_id');
                $t->unsignedInteger('version');
                $t->json('config');
                $t->unsignedBigInteger('created_by')->default(0);
                $t->timestamp('created_at')->nullable();
                $t->unique(['rule_id', 'version'], 'jdy2_counter_versions_once');
            },
            // 被改的那个数：上下限、不够时怎么办，所有规则共用
            self::FIELDS => static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('system_id');
                $t->unsignedBigInteger('column_id');
                $t->string('field', 100);
                $t->string('code', 100);
                $t->string('label', 100)->default('');
                $t->unsignedTinyInteger('decimals')->default(2);
                $t->decimal('min_value', 24, 6)->nullable();
                $t->decimal('max_value', 24, 6)->nullable();
                $t->string('on_exceed', 8)->default('block');
                $t->boolean('controlled')->default(false);   // 启用过的规则在管它：别处来的改动一律不收
                $t->timestamps();
                $t->unique(['system_id', 'column_id', 'field'], 'jdy2_counter_fields_once');
            },
            // 真正的数在这里。hold_out / hold_in = 已经占住、还没落账的
            self::BALANCES => static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('field_id');
                $t->string('record_id', 24);
                $t->string('dim', 64)->default('');
                $t->decimal('value', 24, 6)->default(0);
                $t->decimal('hold_out', 24, 6)->default(0);
                $t->decimal('hold_in', 24, 6)->default(0);
                $t->unsignedBigInteger('seq')->default(0);
                $t->boolean('stale')->default(false)->index('jdy2_counter_balances_stale');   // 新数还没写回那条记录
                $t->timestamps();
                $t->unique(['field_id', 'record_id', 'dim'], 'jdy2_counter_balances_once');
            },
            // 一张单一行：state settled / pending（占住了还没落账）/ review（待核对）
            self::DOCS => static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('system_id');
                $t->unsignedBigInteger('column_id');
                $t->string('record_id', 24);
                $t->string('state', 16)->default('settled');
                $t->string('op_id', 32)->default('');
                $t->string('last_op', 32)->default('');
                $t->json('locks')->nullable();
                $t->json('plan')->nullable();
                $t->unsignedBigInteger('since_ts')->default(0);
                $t->string('note', 500)->default('');
                $t->timestamps();
                $t->unique(['system_id', 'record_id'], 'jdy2_counter_docs_once');
                $t->index(['state', 'since_ts'], 'jdy2_counter_docs_state');
            },
            self::AMOUNTS => static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('doc_id');
                $t->unsignedBigInteger('rule_id');
                $t->unsignedInteger('rule_version');
                $t->unsignedBigInteger('balance_id');
                $t->decimal('counted', 24, 6);
                $t->unique(['doc_id', 'rule_id', 'balance_id'], 'jdy2_counter_amounts_once');
                $t->index(['balance_id'], 'jdy2_counter_amounts_balance');
            },
            // 流水只增不改。同一次操作、同一条规则、同一个数只能有一条
            self::LEDGER => static function (Blueprint $t): void {
                $t->bigIncrements('id');
                $t->unsignedBigInteger('balance_id');
                $t->unsignedBigInteger('seq');
                $t->decimal('delta', 24, 6);
                $t->decimal('after_value', 24, 6);
                $t->string('reason', 16);
                $t->unsignedBigInteger('doc_id')->default(0);
                $t->unsignedBigInteger('rule_id')->default(0);
                $t->unsignedInteger('rule_version')->default(0);
                $t->string('op_id', 32);
                $t->boolean('exceeded')->default(false);
                $t->unsignedBigInteger('actor_id')->default(0);
                $t->string('note', 500)->default('');
                $t->unsignedBigInteger('created_ts');
                $t->unique(['balance_id', 'seq'], 'jdy2_counter_ledger_seq');
                $t->unique(['op_id', 'rule_id', 'balance_id'], 'jdy2_counter_ledger_once');
                $t->index(['doc_id'], 'jdy2_counter_ledger_doc');
            },
        ];
    }
}
