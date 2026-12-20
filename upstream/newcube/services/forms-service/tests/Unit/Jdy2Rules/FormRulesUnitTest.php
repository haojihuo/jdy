<?php

namespace Tests\Unit\Jdy2Rules;

use App\Jdy2Rules\FormRuleEngine;
use App\Jdy2Rules\PatternChecks;
use App\Jdy2Rules\RuleConfigValidator;
use App\Jdy2Rules\RuleSchema;
use App\Jdy2Rules\ValueTools;
use Tests\TestCase;

/**
 * jdy2 overlay（第四波 Z2）：规则引擎里的纯函数——规范化、条件、格式校验位、ReDoS 防护、配置校验。不碰库。
 */
class FormRulesUnitTest extends TestCase
{
    private const SCHEMA = [
        ['id' => 'f1', 'code' => 'name', 'type' => 'input_text', 'label' => '名称'],
        ['id' => 'f2', 'code' => 'amount', 'type' => 'number', 'label' => '金额'],
        ['id' => 'f3', 'code' => 'start', 'type' => 'date_time', 'label' => '开始'],
        ['id' => 'f4', 'code' => 'end', 'type' => 'date_time', 'label' => '结束'],
        ['id' => 'f5', 'code' => 'status', 'type' => 'radio', 'label' => '状态', 'specialSettings' => ['options' => [['label' => '跟进'], ['label' => '关闭']]]],
        ['id' => 'f6', 'code' => 'tags', 'type' => 'checkbox', 'label' => '标签'],
        ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细'],
        ['id' => 'c1', 'code' => 'price', 'type' => 'number', 'label' => '单价', 'parentId' => 'sf'],
        ['id' => 'tb', 'code' => 'tabs1', 'type' => 'tabs', 'label' => '页签'],
        ['id' => 'f7', 'code' => 'remark', 'type' => 'textarea', 'label' => '备注', 'parentId' => 'tb'],
        ['id' => 'f8', 'code' => 'cust', 'type' => 'select_data', 'label' => '客户', 'specialSettings' => ['sourceSystemId' => 1, 'sourceColumnId' => 9]],
    ];

    public function test_normalize_text_trims_halfwidths_and_lowercases(): void
    {
        $this->assertSame('acme 1', ValueTools::normalizeText("  ＡＣＭＥ　１\u{3000}"));
        $this->assertSame('abc', ValueTools::normalizeText(' Abc '));
        $this->assertSame('中文', ValueTools::normalizeText('中文'));
    }

    public function test_conditions(): void
    {
        $this->assertTrue(ValueTools::test('重点跟进', 'eq', '重点跟进'));
        $this->assertTrue(ValueTools::test(' ＡＢ ', 'eq', 'ab'));
        $this->assertFalse(ValueTools::test('A', 'ne', 'a'));
        $this->assertTrue(ValueTools::test(['x', 'y'], 'eq', 'y'));
        $this->assertTrue(ValueTools::test(['x', 'y'], 'in', ['z', 'x']));
        $this->assertTrue(ValueTools::test(['x'], 'not_in', ['z']));
        $this->assertTrue(ValueTools::test(null, 'empty', null));
        $this->assertTrue(ValueTools::test('  ', 'empty', null));
        $this->assertTrue(ValueTools::test([], 'empty', null));
        $this->assertTrue(ValueTools::test(['id' => 3], 'not_empty', null));
        $this->assertTrue(ValueTools::test(10, 'gt', '9.5'));
        $this->assertTrue(ValueTools::test('2026-01-01', 'lt', '2026-02-01'));
        $this->assertFalse(ValueTools::test('', 'gt', 1));
        $this->assertTrue(ValueTools::test(5, 'eq', '5.0'));
        $this->assertTrue(ValueTools::same(' a ', 'a'));
        $this->assertFalse(ValueTools::same('a', 'A'));
        $this->assertTrue(ValueTools::same(1, '1.0'));
        $this->assertTrue(ValueTools::same(null, ''));
    }

    public function test_uscc_check_digit(): void
    {
        foreach (['91350100M000100Y43', '91440300708461136T'] as $ok) {
            $this->assertTrue(PatternChecks::isUscc($ok), $ok);
        }
        $this->assertTrue(PatternChecks::matches('uscc', ' ９１３５０１００Ｍ０００１００Ｙ４３ '));
        $this->assertTrue(PatternChecks::isUscc('91350100m000100y43'));
        foreach (['91350100M000100Y44', '91350100M000100Y4', '91350100I000100Y43', ''] as $bad) {
            $this->assertFalse(PatternChecks::isUscc($bad), $bad);
        }
    }

    public function test_id_card_check_digit(): void
    {
        $this->assertTrue(PatternChecks::isIdCard('11010519491231002X'));
        $this->assertTrue(PatternChecks::isIdCard('11010519491231002x'));
        $this->assertTrue(PatternChecks::isIdCard('440308199901010012'));
        $this->assertFalse(PatternChecks::isIdCard('110105194912310021'));   // 校验位错
        $this->assertFalse(PatternChecks::isIdCard('110105194902300028'));   // 2 月 30 日
        $this->assertFalse(PatternChecks::isIdCard('11010519491231002'));    // 17 位
        $this->assertFalse(PatternChecks::isIdCard('110105491231002'));      // 15 位旧号不收
    }

    public function test_mobile_tel_email(): void
    {
        $this->assertTrue(PatternChecks::isMobile('13800138000'));
        $this->assertTrue(PatternChecks::isMobile('+86 138-0013-8000'));
        $this->assertFalse(PatternChecks::isMobile('12800138000'));
        $this->assertTrue(PatternChecks::isTel('010-62345678'));
        $this->assertTrue(PatternChecks::isTel('(0571)8888888'));
        $this->assertTrue(PatternChecks::isTel('400-800-1234'));
        $this->assertFalse(PatternChecks::isTel('12345'));
        $this->assertTrue(PatternChecks::isEmail('a.b@example.com'));
        $this->assertFalse(PatternChecks::isEmail('a@'));
    }

    public function test_custom_regex_redos_rejected_on_save_and_bounded_at_runtime(): void
    {
        $orig = ini_get('pcre.backtrack_limit');
        $this->assertNull(PatternChecks::validateCustom('^[A-Z]{2}\d{4}$'));
        $this->assertNotNull(PatternChecks::validateCustom('(a+)+$'));
        $this->assertNotNull(PatternChecks::validateCustom('^(\w+\s?)*$'));
        $this->assertNotNull(PatternChecks::validateCustom('([a-z'));          // 编译不过
        $this->assertNotNull(PatternChecks::validateCustom(str_repeat('a', 201)));
        $this->assertNotNull(PatternChecks::validateCustom("a\x00b"));
        $this->assertNotNull(PatternChecks::validateCustom('(?R)'));
        $this->assertNotNull(PatternChecks::validateCustom('(a)\g<1>'));

        // 就算库里存进了一个坏正则，运行时也不会卡住：回溯超限按「不符合」处理
        $t = microtime(true);
        $this->assertFalse(PatternChecks::customMatches('(a+)+$', str_repeat('a', 5000).'!'));
        $this->assertFalse(PatternChecks::customMatches('(a+)+$', str_repeat('a', 40).'!'));
        $this->assertLessThan(2.0, microtime(true) - $t);
        $this->assertTrue(PatternChecks::customMatches('^[a-z]{2}\d+$', 'AB12', true));
        $this->assertFalse(PatternChecks::customMatches('^[a-z]{2}\d+$', 'AB12', false));
        // 正则里出现定界符相关字符也没问题
        $this->assertTrue(PatternChecks::customMatches('^a/b#c~d$', 'a/b#c~d'));
        $this->assertSame($orig, ini_get('pcre.backtrack_limit'), 'backtrack_limit 已恢复');
    }

    public function test_rule_schema_root_fields_only(): void
    {
        $s = new RuleSchema(self::SCHEMA);
        $this->assertTrue($s->has('name'));
        $this->assertTrue($s->has('remark'));     // 在页签里，仍是主表字段
        $this->assertFalse($s->has('price'));     // 子表列
        $this->assertFalse($s->has('lines'));     // 子表容器
        $this->assertFalse($s->has('tabs1'));
        $this->assertSame('名称', $s->label('name'));
    }

    public function test_config_validator(): void
    {
        $s = new RuleSchema(self::SCHEMA);
        $v = new RuleConfigValidator;

        [$r, $e] = $v->validate(['type' => 'unique', 'config' => ['fields' => ['name', 'amount']]], $s);
        $this->assertSame([], $e);
        $this->assertSame(['name', 'amount'], $r['config']['fields']);
        $this->assertSame(['create', 'update', 'import'], $r['apply_on']);

        [$r, $e] = $v->validate(['type' => 'unique', 'config' => ['fields' => ['price']]], $s);
        $this->assertNull($r);
        $this->assertArrayHasKey('config.fields', $e);

        [$r, $e] = $v->validate(['type' => 'unique', 'config' => ['fields' => ['name', 'amount', 'start', 'end']]], $s);
        $this->assertNull($r);

        [$r, $e] = $v->validate(['type' => 'range', 'config' => ['field' => 'end', 'min' => ['kind' => 'field', 'field' => 'start']]], $s);
        $this->assertSame([], $e);
        [$r, $e] = $v->validate(['type' => 'range', 'config' => ['field' => 'amount', 'min' => ['kind' => 'value', 'value' => 10], 'max' => ['kind' => 'value', 'value' => 1]]], $s);
        $this->assertArrayHasKey('config.max', $e);
        [$r, $e] = $v->validate(['type' => 'range', 'config' => ['field' => 'name', 'min' => ['kind' => 'value', 'value' => 1]]], $s);
        $this->assertArrayHasKey('config.field', $e);

        [$r, $e] = $v->validate(['type' => 'pattern', 'config' => ['field' => 'name', 'preset' => 'custom', 'regex' => '(a+)+$']], $s);
        $this->assertArrayHasKey('config.regex', $e);

        [$r, $e] = $v->validate(['type' => 'required_if', 'config' => ['when' => ['field' => 'status', 'op' => 'eq', 'value' => '关闭'], 'fields' => ['remark']]], $s);
        $this->assertSame([], $e);
        [$r, $e] = $v->validate(['type' => 'required_if', 'config' => ['when' => ['field' => 'status', 'op' => 'zz', 'value' => 'x'], 'fields' => ['remark']]], $s);
        $this->assertArrayHasKey('config.when.op', $e);

        [$r, $e] = $v->validate(['type' => 'ref_precondition', 'config' => ['field' => 'cust', 'target_field' => 'cstatus', 'op' => 'eq', 'value' => '重点跟进']], $s);
        $this->assertSame([], $e);
        $this->assertSame(9, $r['config']['source_column_id']);
        [$r, $e] = $v->validate(['type' => 'ref_precondition', 'config' => ['field' => 'name', 'target_field' => 'x', 'op' => 'eq', 'value' => 'y']], $s);
        $this->assertArrayHasKey('config.field', $e);

        [$r, $e] = $v->validate(['type' => 'lock', 'config' => ['fields' => ['amount']]], $s);
        $this->assertArrayHasKey('config.when', $e);
        [$r, $e] = $v->validate(['type' => 'lock', 'config' => ['date' => ['field' => 'start', 'days' => 3]]], $s);
        $this->assertSame([], $e);
        $this->assertSame('within', $r['config']['date']['mode'], '没写 mode 时默认 within（日期后 N 天内锁定）');
        $this->assertSame(['update', 'import'], $r['apply_on']);

        [$r, $e] = $v->validate(['type' => 'nope'], $s);
        $this->assertArrayHasKey('type', $e);
    }

    public function test_lock_date_condition(): void
    {
        $cfg = ['date' => ['field' => 'd', 'days' => 3, 'mode' => 'expired']];
        $now = strtotime('2026-12-09 10:00:00 +08:00');
        $this->assertTrue(FormRuleEngine::lockActive($cfg, ['d' => '2026-12-06'], $now));
        $this->assertFalse(FormRuleEngine::lockActive($cfg, ['d' => '2026-12-07'], $now));
        $this->assertFalse(FormRuleEngine::lockActive($cfg, ['d' => ''], $now));
        $cfg['date']['mode'] = 'within';
        $this->assertTrue(FormRuleEngine::lockActive($cfg, ['d' => '2026-12-07'], $now));
        $this->assertFalse(FormRuleEngine::lockActive($cfg, ['d' => '2026-12-06'], $now));
        // 不写 mode = within：处置日 + 3 天内锁、之后放开
        $default = ['date' => ['field' => 'd', 'days' => 3]];
        $this->assertTrue(FormRuleEngine::lockActive($default, ['d' => '2026-12-07'], $now));
        $this->assertTrue(FormRuleEngine::lockActive($default, ['d' => '2026-12-09'], $now));
        $this->assertFalse(FormRuleEngine::lockActive($default, ['d' => '2026-12-06'], $now));
        $both = ['when' => ['field' => 's', 'op' => 'eq', 'value' => '关闭'], 'date' => ['field' => 'd', 'days' => 0, 'mode' => 'expired']];
        $this->assertTrue(FormRuleEngine::lockActive($both, ['s' => '关闭', 'd' => '2026-12-01'], $now));
        $this->assertFalse(FormRuleEngine::lockActive($both, ['s' => '跟进', 'd' => '2026-12-01'], $now));
    }

    public function test_loose_regex_matches_variants_only(): void
    {
        $re = '/'.str_replace('/', '\/', FormRuleEngine::looseRegex(ValueTools::normalizeText('Acme-1 [x]'))).'/su';
        foreach (['acme-1 [x]', ' ACME-1 [X] ', 'ＡＣＭＥ－１　［ｘ］'] as $ok) {
            $this->assertSame(1, preg_match($re, $ok), $ok);
        }
        foreach (['acme-1 [x]y', 'acme-2 [x]', 'acme1 [x]'] as $bad) {
            $this->assertSame(0, preg_match($re, $bad), $bad);
        }
        $this->assertSame(1, preg_match('/'.FormRuleEngine::looseRegex('a.b*c\\').'/su', 'A.B*C\\'));
        $this->assertSame(0, preg_match('/'.FormRuleEngine::looseRegex('a.b').'/su', 'axb'));
    }
}
