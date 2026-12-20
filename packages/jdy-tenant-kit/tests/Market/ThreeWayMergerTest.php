<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Merge3\ThreeWayMerger;
use Jdy2\TenantKit\Portable\PortablePackage;
use PHPUnit\Framework\TestCase;

/**
 * 质量闸门 3：三方合并的字段级冲突用例（M3 §6.2）。base = 已装 1.0.0，theirs = 新版 2.0.0，ours = 客户现状。
 */
final class ThreeWayMergerTest extends TestCase
{
    private static function f(string $id, string $code, string $type, string $label, array $settings = []): array
    {
        return ['id' => $id, 'code' => $code, 'type' => $type, 'label' => $label, 'visible' => true, 'required' => false, 'specialSettings' => $settings];
    }

    private static function pkg(string $version, array $fields, array $extra = [], int $seq = 6): PortablePackage
    {
        $p = new PortablePackage(['format' => 'jdpkg/1', 'package' => ['kind' => 'system', 'version' => $version]]);
        $p->put('sys', 'system', '安全管理', null, ['name' => '安全管理', 'icon' => null]);
        $p->put('col:h', 'column', '隐患登记', 'sys', ['name' => '隐患登记', 'node_type' => 'flow_form']);
        $p->put('form:h', 'form', '隐患登记', 'col:h', ['formSchema' => ['title' => '隐患登记', 'layoutMode' => 'double'], 'fieldSchema' => $fields], ['code_seq' => $seq]);
        $p->put('flow:h', 'approval', '隐患登记', 'col:h', ['flow' => ['nodes' => [['id' => 'a1', 'type' => 'approval', 'name' => '审批']]]]);
        $p->put('print:h/n', 'print', '通知书', 'col:h', ['name' => '通知书', 'body' => ['paper' => ['size' => 'A4']]], ['default' => true]);
        $p->put('publish:h', 'publish_scope', '隐患登记', 'col:h', ['scopes' => [['member_scope' => 'all', 'data_scope' => 'manage_own']]]);
        foreach ($extra as $k => $o) {
            $p->put($k, $o[0], $o[1], $o[2], $o[3], $o[4] ?? []);
        }

        return $p;
    }

    private static function baseFields(): array
    {
        return [
            self::f('fld_1', 'title', 'input_text', '隐患描述', ['maxLength' => 200]),
            self::f('fld_2', 'level', 'select', '隐患等级', ['options' => [['label' => '一般'], ['label' => '重大']]]),
            self::f('fld_3', 'area', 'input_text', '区域'),
            self::f('fld_4', 'cost', 'number', '费用'),
            self::f('fld_5', 'note', 'input_text', '备注'),
            self::f('fld_6', 'score', 'number', '评分'),
        ];
    }

    /** @return array<string, array<string, mixed>> */
    private static function fields(PortablePackage $p): array
    {
        $out = [];
        foreach ($p->get('form:h')['data']['fieldSchema'] as $f) {
            $out[$f['code']] = $f;
        }

        return $out;
    }

    private function merge(array $theirsFields, array $oursFields, array $decisions = [], ?callable $tweak = null): array
    {
        $base = self::pkg('1.0.0', self::baseFields());
        $theirs = self::pkg('2.0.0', $theirsFields, [], 8);
        $ours = self::pkg('1.0.0', $oursFields, [], 10002);
        if ($tweak !== null) {
            $tweak($base, $theirs, $ours);
        }

        return (new ThreeWayMerger())->merge($base, $theirs, $ours, $decisions);
    }

    public function test_nothing_changed_by_vendor_keeps_ours_exactly(): void
    {
        $ours = self::baseFields();
        $ours[0]['label'] = '客户改的描述';
        $r = $this->merge(self::baseFields(), $ours);
        $this->assertSame('客户改的描述', self::fields($r['merged'])['title']['label']);
        $this->assertSame([], $r['items']);
        $this->assertSame([], $r['changed']);
    }

    public function test_field_level_cases(): void
    {
        $t = self::baseFields();
        $t[0]['label'] = '隐患描述（新）';                                             // 只有厂商改 label → 取厂商
        $t[1]['specialSettings']['options'][] = ['label' => '较大'];                  // 厂商加选项
        $t[2]['label'] = '所在区域';                                                  // 两边都改 label → 客户的（kept）
        $t[3]['type'] = 'currency';                                                   // 厂商改类型（兼容）→ auto
        $t[3]['specialSettings']['precision'] = 2;                                    // 两边都改同一个设置 → decide
        unset($t[4]);                                                                 // 厂商删字段 → 隐藏
        $t[5]['type'] = 'input_text';                                                 // 厂商改类型（number→text 兼容）
        $t = array_values($t);
        array_splice($t, 1, 0, [self::f('fld_7', 'deadline', 'date', '整改期限')]);   // 厂商加字段（插在 title 后）

        $o = self::baseFields();
        $o[1]['specialSettings']['options'][] = ['label' => '特大'];                  // 客户也加选项
        $o[2]['label'] = '区域（客户叫法）';
        $o[3]['specialSettings']['precision'] = 0;
        $o[5]['label'] = '客户评分';                                                  // 客户改了 label，厂商改了类型 → 两样都要
        $o[] = self::f('fld_7', 'field_10001', 'input_text', '客户加的字段');          // 客户加字段，id 与厂商新字段撞了

        $r = $this->merge($t, $o);
        $f = self::fields($r['merged']);

        $this->assertSame('隐患描述（新）', $f['title']['label']);
        $this->assertSame(['一般', '重大', '特大', '较大'], array_column($f['level']['specialSettings']['options'], 'label'));
        $this->assertSame('区域（客户叫法）', $f['area']['label']);
        $this->assertSame('currency', $f['cost']['type']);
        $this->assertSame(0, $f['cost']['specialSettings']['precision'], 'decide 默认客户的');
        $this->assertFalse($f['note']['visible'], '厂商删掉的字段保留并隐藏');
        $this->assertSame('input_text', $f['score']['type']);
        $this->assertSame('客户评分', $f['score']['label']);
        $this->assertArrayHasKey('deadline', $f);
        $this->assertSame('fld_u1', $f['deadline']['id'], '撞 id 的新字段换 id');
        $this->assertSame('fld_7', $f['field_10001']['id'], '客户字段 id 不动');
        $this->assertSame(['title', 'deadline', 'level', 'area', 'cost', 'note', 'score', 'field_10001'], array_keys($f), '新字段插在它在新版里的前一个字段之后');
        $this->assertSame(10002, $r['merged']->get('form:h')['meta']['code_seq']);

        $this->assertSame(['form:h#field:cost.specialSettings.precision'], $r['undecided']);
        $kept = array_column(array_filter($r['items'], static fn ($i) => $i['bucket'] === 'kept'), 'path');
        $this->assertContains('field:area.label', $kept);
        $this->assertContains('form:h', $r['changed']);
    }

    public function test_decision_theirs_is_applied(): void
    {
        $t = self::baseFields();
        $t[3]['specialSettings']['precision'] = 2;
        $o = self::baseFields();
        $o[3]['specialSettings']['precision'] = 0;
        $r = $this->merge($t, $o, ['form:h#field:cost.specialSettings.precision' => 'theirs']);
        $this->assertSame(2, self::fields($r['merged'])['cost']['specialSettings']['precision']);
        $this->assertSame([], $r['undecided']);
    }

    public function test_incompatible_type_change_goes_to_decide(): void
    {
        $t = self::baseFields();
        $t[1]['type'] = 'member_picker';
        $r = $this->merge($t, self::baseFields(), [], function ($b, $th, $o) {
            $o->objects['sys']['data']['icon'] = 'x';   // 让 ours ≠ base，走字段级
            $fo = $o->objects['form:h']['data']['fieldSchema'];
            $fo[0]['label'] = '客户改';
            $o->objects['form:h']['data']['fieldSchema'] = $fo;
        });
        $this->assertSame('select', self::fields($r['merged'])['level']['type']);
        $this->assertSame(['form:h#field:level.type'], $r['undecided']);

        $r2 = $this->merge($t, self::baseFields(), ['form:h#field:level.type' => 'theirs'], function ($b, $th, $o) {
            $fo = $o->objects['form:h']['data']['fieldSchema'];
            $fo[0]['label'] = '客户改';
            $o->objects['form:h']['data']['fieldSchema'] = $fo;
        });
        $this->assertSame('member_picker', self::fields($r2['merged'])['level']['type']);
    }

    public function test_customer_deleted_field_is_not_resurrected(): void
    {
        $t = self::baseFields();
        $t[4]['label'] = '备注（新）';
        $o = self::baseFields();
        unset($o[4]);
        $r = $this->merge($t, array_values($o));
        $this->assertArrayNotHasKey('note', self::fields($r['merged']));
    }

    public function test_form_schema_and_object_level_rules(): void
    {
        $r = $this->merge(self::baseFields(), self::baseFields(), [], function (PortablePackage $b, PortablePackage $t, PortablePackage $o) {
            // 表单属性：两边改 layoutMode → 客户的
            $t->objects['form:h']['data']['formSchema']['layoutMode'] = 'triple';
            $o->objects['form:h']['data']['formSchema']['layoutMode'] = 'single';
            $t->objects['form:h']['data']['formSchema']['submitText'] = '提交';
            // 审批两边都改 → 客户的 + 草稿
            $t->objects['flow:h']['data']['flow']['nodes'][0]['name'] = '厂商审批';
            $o->objects['flow:h']['data']['flow']['nodes'][0]['name'] = '客户审批';
            // 打印两边都改 → 客户的 + 副本
            $t->objects['print:h/n']['data']['body']['paper']['size'] = 'A5';
            $o->objects['print:h/n']['data']['body']['paper']['size'] = 'B5';
            // 发布范围：厂商改了、客户没改 → 仍然不覆盖
            $t->objects['publish:h']['data']['scopes'][0]['data_scope'] = 'manage_all';
            // 厂商新增打印 / 删掉栏目
            $t->put('print:h/m', 'print', '验收单', 'col:h', ['name' => '验收单', 'body' => []]);
            $b->put('col:old', 'column', '旧栏目', 'sys', ['name' => '旧栏目', 'node_type' => 'form']);
            $o->put('col:old', 'column', '旧栏目', 'sys', ['name' => '旧栏目', 'node_type' => 'form']);
            $b->put('print:h/old', 'print', '旧模板', 'col:h', ['name' => '旧模板', 'body' => []]);
            $o->put('print:h/old', 'print', '旧模板', 'col:h', ['name' => '旧模板', 'body' => []]);
        });
        $m = $r['merged'];
        $this->assertSame('single', $m->get('form:h')['data']['formSchema']['layoutMode']);
        $this->assertSame('提交', $m->get('form:h')['data']['formSchema']['submitText']);
        $this->assertSame('客户审批', $m->get('flow:h')['data']['flow']['nodes'][0]['name']);
        $this->assertSame([['op' => 'flow_draft', 'key' => 'flow:h']], array_map(static fn ($s) => ['op' => $s['op'], 'key' => $s['key']], $r['side']));
        $this->assertSame('B5', $m->get('print:h/n')['data']['body']['paper']['size']);
        $copy = $m->get('print:h/n_v2_0_0');
        $this->assertNotNull($copy);
        $this->assertSame('A5', $copy['data']['body']['paper']['size']);
        $this->assertSame('通知书（2.0.0）', $copy['name']);
        $this->assertFalse($copy['meta']['default']);
        $this->assertSame('manage_own', $m->get('publish:h')['data']['scopes'][0]['data_scope']);
        $this->assertTrue($m->has('print:h/m'));
        $this->assertTrue($m->has('col:old'), '厂商删栏目不删');
        $this->assertFalse($m->has('print:h/old'), '客户没改过的打印模板跟着删');
    }

    public function test_managed_report(): void
    {
        $b = self::pkg('1.0.0', self::baseFields());
        $o = self::pkg('1.0.0', self::baseFields());
        $o->objects['col:h']['data']['name'] = '改名';
        unset($o->objects['print:h/n']);
        $o->put('col:mine', 'column', '我的', 'sys', ['name' => '我的', 'node_type' => 'form']);
        $rep = (new ThreeWayMerger())->managed($b, $o);
        $this->assertEqualsCanonicalizing([['col:h', 'modified'], ['print:h/n', 'removed'], ['col:mine', 'added']], array_map(static fn ($x) => [$x['key'], $x['op']], $rep));
    }
}
