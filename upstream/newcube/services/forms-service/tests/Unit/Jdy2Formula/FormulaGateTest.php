<?php

namespace Tests\Unit\Jdy2Formula;

use App\Console\Commands\Jdy2FormulaStats;
use App\Jdy2Formula\FormulaGate;
use Tests\TestCase;

/** jdy2 overlay（XI，S05-02）：三档开关下，新增、编辑、子表行、审批用值各怎么办 */
class FormulaGateTest extends TestCase
{
    private string $log = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = sys_get_temp_dir().'/xi-formula-test-'.bin2hex(random_bytes(4));
        config(['jdy2_formula.log_path' => $this->log, 'jdy2_formula.enforce_companies' => '', 'jdy2_form_rules.enabled' => false]);
        $this->mode('enforce');
    }

    protected function tearDown(): void
    {
        foreach ($this->log === '' ? [] : (glob($this->log.'-*.log') ?: []) as $f) {
            unlink($f);
        }
        parent::tearDown();
    }

    private function mode(string $m): void
    {
        config(['jdy2_formula.mode' => $m]);
    }

    /** @return array<string, mixed> */
    private static function f(string $id, string $type, string $label, array $ss = [], array $x = []): array
    {
        return ['id' => 'id_'.$id, 'code' => $id, 'type' => $type, 'label' => $label, 'specialSettings' => $ss] + $x;
    }

    private static function schema(array $extra = []): array
    {
        $dv = static fn (string $t): array => ['defaultMode' => 'formula', 'defaultFormulaText' => $t];

        return array_merge([
            self::f('qty', 'number', '数量'), self::f('price', 'number', '单价'), self::f('floor', 'number', '底价'),
            self::f('amt', 'number', '合计', ['formulaText' => '{数量}*{单价}']),
            self::f('lines', 'subform', '明细'),
            self::f('lq', 'number', '件数', [], ['parentId' => 'id_lines']), self::f('lp', 'number', '价格', [], ['parentId' => 'id_lines']),
            self::f('ls', 'number', '小计', $dv('[明细-件数]*[明细-价格]'), ['parentId' => 'id_lines']),
            self::f('sum', 'number', '总价', $dv('SUM([明细-小计])')),
            self::f('mix', 'number', '含底价', $dv('[数量]*[底价]')),
            self::f('now', 'date_time', '填写时间', $dv('NOW()')),
            self::f('rnd', 'number', '随机', $dv('RAND()')),
        ], $extra);
    }

    private const GOOD = ['qty' => 2, 'price' => 3.5, 'amt' => 7, 'sum' => 20];

    private const LINES = ['id_lines' => [['lq' => 2, 'lp' => 5, 'ls' => 10], ['lq' => 1, 'lp' => 10, 'ls' => 10]]];

    private function update(array $root, ?array $sub = null, array $hidden = [], ?array $schema = null, array $stored = self::GOOD, ?callable $old = null): array
    {
        return FormulaGate::update(1, $schema ?? self::schema(), $stored, static fn (): array => self::LINES, $root, $sub, ['approver' => $hidden !== []], $hidden, $old);
    }

    private function assertRefused(callable $fn, string $title): void
    {
        try {
            $fn();
            $this->fail('应当拒绝');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString($title, $e->getMessage());
            $this->assertDoesNotMatchRegularExpression('/\d{3}/', $e->getMessage(), '提示里不能带出正确的值');
        }
    }

    public function test_create_uses_server_result(): void
    {
        [$root, $sub] = FormulaGate::create(1, self::schema(), ['amt' => 1, 'sum' => 1] + self::GOOD, ['id_lines' => [['lq' => 2, 'lp' => 5, 'ls' => 1], ['lq' => 1, 'lp' => 10, 'ls' => 10]]]);
        $this->assertSame([7, 20, 10], [$root['amt'], $root['sum'], $sub['id_lines'][0]['ls']]);
        // 没带的补上
        [$root] = FormulaGate::create(1, self::schema(), ['qty' => 2, 'price' => 3.5], self::LINES);
        $this->assertSame([7, 20], [$root['amt'], $root['sum']]);
    }

    public function test_off_and_log_never_change_data(): void
    {
        foreach (['off', 'log'] as $m) {
            $this->mode($m);
            $fake = ['amt' => 1] + self::GOOD;
            $this->assertSame([$fake, self::LINES], FormulaGate::create(1, self::schema(), $fake, self::LINES));
            $this->assertSame([['amt' => 1], null], $this->update(['amt' => 1]));
            $this->assertSame(['codes' => []], FormulaGate::fieldMap(1, ['codes' => []], self::schema(), $fake, []));
            $this->assertSame(['amt' => 1], FormulaGate::rulesRoot(1, self::schema(), ['amt' => 1], []));
            $this->assertSame(['a' => 1], FormulaGate::syncData(1, ['a' => 1, FormulaGate::SYNC_KEY => ['values' => ['x' => 1]]], self::schema(), [], []), '客户端塞进来的要去掉');
            $this->assertCount($m === 'off' ? 0 : 1, glob($this->log.'-*.log'));
        }
        $text = (string) file_get_contents(glob($this->log.'-*.log')[0]);
        $this->assertStringContainsString('"why":"mismatch"', $text);
        $s = Jdy2FormulaStats::summarize(glob($this->log.'-*.log'));
        $this->assertSame([2, 2, 0], [$s['saves'], $s['problem_saves'], $s['errors']]);
        $this->assertNotSame([], $s['blockers']);
    }

    public function test_single_company_can_enforce_first(): void
    {
        $this->mode('log');
        config(['jdy2_formula.enforce_companies' => '7, 8']);
        $this->assertSame(['log', 'enforce'], [FormulaGate::mode(1), FormulaGate::mode(8)]);
        $this->mode('off');
        $this->assertSame('off', FormulaGate::mode(8));
        $this->mode('写错了');
        $this->assertSame('log', FormulaGate::mode(1));
    }

    public function test_update_accepts_only_stored_or_fresh(): void
    {
        $this->assertSame(['qty' => 4, 'amt' => 7], $this->update(['qty' => 4, 'amt' => 7])[0]);   // 原值
        $this->assertSame(['qty' => 4, 'amt' => 14], $this->update(['qty' => 4, 'amt' => 14])[0]); // 新值
        $this->assertSame(['qty' => 4], $this->update(['qty' => 4])[0]);                           // 没带公式字段
        $this->assertRefused(fn () => $this->update(['qty' => 4, 'amt' => 8]), '合计');
        $this->assertRefused(fn () => $this->update(['amt' => null]), '合计');
    }

    public function test_update_rows_may_move(): void
    {
        $lines = self::LINES['id_lines'];
        $old = ['lq' => 9, 'lp' => 9, 'ls' => 10]; // 改了件数，小计没重算
        $this->assertSame([$old], $this->update([], ['id_lines' => [$old]])[1]['id_lines']);
        $new = ['lq' => 3, 'lp' => 3, 'ls' => 9];
        $this->assertSame([$new, $lines[0], $lines[1]], $this->update([], ['id_lines' => [$new, $lines[0], $lines[1]]])[1]['id_lines']);
        $this->assertRefused(fn () => $this->update([], ['id_lines' => [['lq' => 9, 'lp' => 9, 'ls' => 11]]]), '第 1 行的「小计」');
        // 同一个原值不能拿来用很多次
        $this->assertRefused(fn () => $this->update([], ['id_lines' => [['lq' => 9, 'lp' => 9, 'ls' => 11], $lines[0]]]), '第 1 行的「小计」');
        $this->assertSame(81, $this->update([], ['id_lines' => [$old, $old, $old]])[1]['id_lines'][2]['ls'], '新加的行按新增处理');
    }

    public function test_approver_with_hidden_operand_is_replaced_not_refused(): void
    {
        $stored = ['floor' => 9, 'mix' => 18] + self::GOOD;
        $this->assertSame(18, $this->update(['qty' => 200, 'mix' => 1], null, ['id_floor'], null, $stored)[0]['mix']);
        $this->assertRefused(fn () => $this->update(['qty' => 200, 'amt' => 1], null, ['id_floor'], null, $stored), '合计'); // 和隐藏字段无关的照样拒绝
    }

    public function test_old_definition_is_replaced_not_refused(): void
    {
        $old = self::schema();
        $old[3]['specialSettings']['formulaText'] = '{数量}+{单价}';
        $this->assertSame(14, $this->update(['qty' => 4, 'amt' => 7.5], null, [], null, self::GOOD, static fn (): array => $old)[0]['amt']);
    }

    public function test_time_is_never_refused(): void
    {
        $soon = date_create('now', timezone_open('Asia/Shanghai'))->modify('-20 minutes')->format('Y-m-d H:i:s');
        $this->assertSame($soon, $this->update(['now' => $soon])[0]['now']);
        $fixed = $this->update(['now' => '2001-01-01 00:00:00'])[0]['now'];
        $this->assertGreaterThan('2026', $fixed);
        [$root] = FormulaGate::create(1, self::schema(), ['now' => $soon] + self::GOOD, self::LINES);
        $this->assertSame($soon, $root['now']);
    }

    public function test_relation_hidden_formula_is_dropped(): void
    {
        $schema = self::schema([self::f('kind', 'radio', '类别', ['options' => [['label' => 'A'], ['label' => 'B']]])]);
        $schema[3]['relationConfig'] = ['enabled' => true, 'sourceFieldId' => 'id_kind', 'value' => 'A'];
        [$root] = FormulaGate::create(1, $schema, ['kind' => 'B', 'amt' => 5] + self::GOOD, self::LINES);
        $this->assertArrayNotHasKey('amt', $root);
        [$root] = FormulaGate::create(1, $schema, ['kind' => 'A', 'amt' => 5] + self::GOOD, self::LINES);
        $this->assertSame(7, $root['amt']);
    }

    public function test_approval_gets_fresh_and_unverified(): void
    {
        $f = FormulaGate::fieldMap(1, ['codes' => ['x' => 'y']], self::schema(), ['qty' => 100, 'price' => 100, 'amt' => 1, 'sum' => 1, 'rnd' => 0.3], ['id_lines' => [['lq' => 2, 'lp' => 5, 'ls' => 1]]])['formula'];
        $this->assertSame(10000, $f['values']['id_amt']);
        $this->assertSame(10, $f['values']['id_sum']);
        $this->assertSame(['id_ls' => 10], $f['rows']['id_lines'][0]);
        $this->assertSame(['id_rnd'], $f['unverified']);
    }

    public function test_formula_without_result_is_unverified_for_approval(): void
    {
        // 用到的费率从来没填过：电脑端算不出结果，保留原来的内容
        $schema = self::schema([self::f('rate', 'number', '费率(%)'), self::f('bad', 'input_text', '说明', ['defaultMode' => 'formula', 'defaultFormulaText' => 'IF([数量]>1,[费率(%)],0)'])]);
        [$root] = FormulaGate::create(1, $schema, ['qty' => 2, 'bad' => '手填'], []);
        $this->assertSame('手填', $root['bad'], '没有结果、又能手填的，保留填写的内容');
        $this->assertContains('id_bad', FormulaGate::fieldMap(1, [], $schema, $root, self::LINES)['formula']['unverified']);
    }

    public function test_generated_document_is_kept(): void
    {
        [$root] = FormulaGate::create(1, self::schema(), ['qty' => 2, 'price' => 3.5, 'amt' => 100], [], ['trusted' => true]);
        $this->assertSame(100, $root['amt']);
    }

    public function test_line_checks_only_that_row(): void
    {
        $this->assertSame(6, FormulaGate::line(1, self::schema(), ['amt' => 999], 'id_lines', ['lq' => 2, 'lp' => 3, 'ls' => 1], null)['ls']);
        $this->assertRefused(fn () => FormulaGate::line(1, self::schema(), [], 'id_lines', ['lq' => 2, 'lp' => 3, 'ls' => 1], ['lq' => 1, 'lp' => 3, 'ls' => 3]), '小计');
    }

    public function test_broken_schema_never_blocks_saving(): void
    {
        $weird = [null, 5, ['id' => ['x']], ['id' => 'a', 'code' => 'a', 'type' => 'number', 'label' => 'A', 'parentId' => 'a', 'specialSettings' => ['formulaText' => '{{{', 'defaultFormulaText' => ['x']]]];
        $this->assertSame([], FormulaGate::create(1, $weird, ['a' => 1], [])[1]);
        $s = Jdy2FormulaStats::summarize(glob($this->log.'-*.log') ?: []);
        $this->assertSame(0, $s['errors']);
    }
}
