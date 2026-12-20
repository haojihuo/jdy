<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Security\MarketLinter;
use Jdy2\TenantKit\Tests\Market\Support\MarketTestCase;
use Jdy2\TenantKit\Tests\Support\Fixture;

final class MarketLinterTest extends MarketTestCase
{
    public function test_clean_export_passes(): void
    {
        ['package' => $pkg, 'report' => $rep] = $this->exportSource();
        // Fixture 的看板组件是简化形状、没有 style（真实看板都有），补上，否则 WIDGET_MISSING_STYLE
        $pkg->objects['page:an_quan_kan_ban']['data']['schema']['widgets'][0]['style'] = ['w' => 4, 'h' => 2];
        $items = (new MarketLinter())->lint($pkg, $this->read($this->src, $this->srcDocs, $this->ids['app']), $rep);
        $this->assertFalse(MarketLinter::hasErrors($items), json_encode($items, JSON_UNESCAPED_UNICODE));
    }

    public function test_market_rules(): void
    {
        $p = new PortablePackage(['package' => ['kind' => 'system', 'version' => '1.0.0'], 'roles' => [['key' => 'role:a']]]);
        $p->put('sys', 'system', 'S', null, ['name' => 'S']);
        $p->put('col:h', 'column', 'H', 'sys', ['name' => 'H', 'node_type' => 'flow_form']);
        $p->put('form:h', 'form', 'H', 'col:h', ['fieldSchema' => [
            Fixture::field('fld_1', '_bad', 'input_text', 'A'),
            Fixture::field('fld_2', 'dup', 'serial_number', 'B'),
            Fixture::field('fld_3', 'dup', 'serial_number', 'C'),
            Fixture::field('fld_4', 'dept', 'department', '部门'),
            Fixture::field('fld_5', 'x', 'select_data', 'X', ['sourceColumnId' => ['$ref' => 'ext:col:99']]),
        ]]);
        $p->put('flow:h', 'approval', 'H', 'col:h', ['flow' => ['nodes' => [
            ['id' => 'a', 'type' => 'approval', 'approver' => ['mode' => 'role', 'members' => [['$role' => 'role:nope', 'as' => 'obj_str']]]],
            ['id' => 'c', 'type' => 'condition', 'rules' => [['fieldId' => 'fld_404'], ['fieldId' => 'fld_4']]],
        ]]]);
        $p->put('print:h/p', 'print', 'P', 'col:h', ['name' => 'P', 'body' => ['cells' => array_fill(0, 51, [['value' => '']]), 'merges' => [['r' => 0, 'c' => 0, 'rs' => 1, 'cs' => 5]]]]);
        $p->put('col:b', 'column', 'B', 'sys', ['name' => 'B', 'node_type' => 'dashboard']);
        $p->put('page:b', 'page', 'B', 'col:b', ['kind' => 'dashboard', 'schema' => ['widgets' => [['id' => 'w']]]]);
        $p->put('df:d', 'dataflow', 'D', null, ['nodes' => [['type' => 'input', 'config' => ['select_field_codes' => ['a']]], ['type' => 'field', 'config' => ['formula_fields' => [['expression' => '[a]+[b]']]]]]]);
        $p->put('dg:1', 'docgen', '1', null, ['source_column_id' => ['$ref' => 'col:h'], 'target_column_id' => ['$ref' => 'col:b'], 'config' => []]);
        $p->put('dg:2', 'docgen', '2', null, ['source_column_id' => ['$ref' => 'col:b'], 'target_column_id' => ['$ref' => 'col:h'], 'config' => []]);
        $p->put('print:h/t', 'print', 'T', 'col:h', ['name' => 'T', 'body' => ['cells' => [[['binding' => ['fieldCode' => ['$field' => 'f.zz', 'as' => 'code']]]]]]]);

        $codes = array_column((new MarketLinter())->lint($p), 'code');
        foreach (['FIELD_CODE_INVALID', 'FIELD_CODE_DUPLICATE', 'MULTI_SERIAL', 'APPROVER_ROLE_MODE', 'ROLE_UNDECLARED', 'CONDITION_FIELD_MISSING', 'DEPT_CONDITION',
            'PRINT_OUT_OF_BOUNDS', 'WIDGET_MISSING_STYLE', 'DF_FORMULA_FIELD_NOT_SELECTED', 'DOCGEN_CYCLE', 'EXTERNAL_REF', 'REQUIRES_FIELDS_UNCOVERED'] as $c) {
            $this->assertContains($c, $codes, $c.' 没报');
        }
    }

    /** K1：「检查不通过 → 重新整改」（auto.on=rejected）、只能手工生成的规则构成的环不算无条件成环；全是 approved 的环照样报 */
    public function test_docgen_reject_loop_is_not_a_cycle(): void
    {
        $p = new PortablePackage(['package' => ['kind' => 'system', 'version' => '1.0.0']]);
        $p->put('dg:fix-check', 'docgen', '整改→检查', null, ['source_column_id' => ['$ref' => 'col:fix'], 'target_column_id' => ['$ref' => 'col:check'], 'config' => ['auto' => ['enabled' => true, 'on' => 'approved']]]);
        $p->put('dg:check-fix', 'docgen', '检查不通过→重新整改', null, ['source_column_id' => ['$ref' => 'col:check'], 'target_column_id' => ['$ref' => 'col:fix'], 'config' => ['auto' => ['enabled' => true, 'on' => 'rejected']]]);
        $p->put('dg:check-review', 'docgen', '检查→复核', null, ['source_column_id' => ['$ref' => 'col:check'], 'target_column_id' => ['$ref' => 'col:review'], 'config' => ['auto' => ['enabled' => true, 'on' => 'approved']]]);
        $p->put('dg:review-fix', 'docgen', '复核手工退回', null, ['source_column_id' => ['$ref' => 'col:review'], 'target_column_id' => ['$ref' => 'col:fix'], 'config' => ['auto' => ['enabled' => false, 'on' => 'approved']]]);
        $this->assertNotContains('DOCGEN_CYCLE', array_column((new MarketLinter())->lint($p), 'code'));

        $p->put('dg:review-fix', 'docgen', '复核自动退回', null, ['source_column_id' => ['$ref' => 'col:review'], 'target_column_id' => ['$ref' => 'col:fix'], 'config' => ['auto' => ['enabled' => true, 'on' => 'approved']]]);
        $this->assertContains('DOCGEN_CYCLE', array_column((new MarketLinter())->lint($p), 'code'), '全是审批通过自动生成的环仍要报');
    }

    public function test_version_lint(): void
    {
        $mk = static function (string $v, array $fields, array $extra = []): PortablePackage {
            $p = new PortablePackage(['package' => ['kind' => 'system', 'version' => $v]] + $extra);
            $p->put('form:h', 'form', '隐患', null, ['fieldSchema' => $fields]);

            return $p;
        };
        $f1 = [Fixture::field('fld_1', 'a', 'input_text', 'A'), Fixture::field('fld_2', 'b', 'number', 'B')];
        $prev = $mk('1.2.0', $f1);
        $lint = new MarketLinter();

        $this->assertSame([], $lint->versionLint($prev, $mk('1.3.0', array_merge($f1, [Fixture::field('fld_3', 'c', 'date', 'C')]))));
        $this->assertSame(['VERSION_PATCH_ADDS'], array_column($lint->versionLint($prev, $mk('1.2.1', array_merge($f1, [Fixture::field('fld_3', 'c', 'date', 'C')]))), 'code'));
        $this->assertSame(['VERSION_NOT_INCREASED'], array_column($lint->versionLint($prev, $mk('1.2.0', $f1)), 'code'));

        $removed = [$f1[0]];
        $codes = array_column($lint->versionLint($prev, $mk('1.3.0', $removed)), 'code');
        $this->assertEqualsCanonicalizing(['VERSION_BUMP_TOO_SMALL', 'MIGRATION_REQUIRED', 'BREAKING_NOT_DECLARED'], $codes);

        $major = $mk('2.0.0', $removed, ['compat' => ['breaking' => true]]);
        $major->put('migration:1.x__2.0.0', 'migration', 'm', null, ['from' => '1.x', 'to' => '2.0.0', 'steps' => []]);
        $this->assertSame([], $lint->versionLint($prev, $major));
    }
}
