<?php

namespace Tests\Unit\Jdy2Delegation;

use App\Support\Jdy2\Delegation\DelegateScope;
use PHPUnit\Framework\TestCase;

/** jdy2 overlay 新增测试（合作伙伴 F 包）：委托范围的计算（默认拒绝、操作映射、列表裁剪）。 */
class DelegateScopeTest extends TestCase
{
    private function scope(): DelegateScope
    {
        return new DelegateScope(['systems' => [
            ['system_id' => 11, 'mode' => 'data', 'columns' => [
                ['column_id' => 101, 'ops' => ['view']],
                ['column_id' => 102, 'ops' => ['view', 'create', 'update', 'delete', 'export', 'hack']],
                ['column_id' => 103, 'ops' => []],
            ]],
            ['system_id' => -1, 'columns' => [['column_id' => 1, 'ops' => ['view']]]],
            ['system_id' => 12],
        ]], 'production');
    }

    public function test_systems_and_columns_default_deny(): void
    {
        $s = $this->scope();
        $this->assertSame([11, 12], $s->systemIds());
        $this->assertTrue($s->hasSystem(11));
        $this->assertFalse($s->hasSystem(99));
        $this->assertSame([101, 102], $s->columnIds(11));
        $this->assertSame([], $s->columnIds(12));
        $this->assertSame(['view', 'create', 'update', 'delete'], $s->ops(11, 102)); // export 等不认识的操作被丢弃
        $this->assertSame([], $s->ops(11, 103));
        $this->assertSame([], $s->ops(12, 101));
    }

    public function test_effective_access_maps_ops(): void
    {
        $s = $this->scope();
        $ro = $s->effectiveAccess(11, 101);
        $this->assertTrue($ro['can_read']);
        $this->assertFalse($ro['can_create']);
        $this->assertFalse($ro['can_mutate']);
        $this->assertFalse($ro['is_super_admin']);
        $this->assertSame('manage_all', $ro['data_scope']);
        $rw = $s->effectiveAccess(11, 102);
        $this->assertTrue($rw['can_create'] && $rw['can_mutate'] && $rw['can_read']);
        $this->assertNull($s->effectiveAccess(11, 103));
        $this->assertNull($s->effectiveAccess(11, 999));
        $this->assertNull($s->effectiveAccess(99, 101));
    }

    public function test_filter_systems(): void
    {
        $out = $this->scope()->filterSystems([['id' => 11, 'name' => 'a'], ['id' => 13], (object) ['id' => 12], 'junk', ['name' => 'no id']]);
        $this->assertCount(2, $out);
        $this->assertSame(11, $out[0]['id']);
    }

    public function test_garbage_scope_is_empty(): void
    {
        foreach ([null, 'x', ['systems' => 'x'], []] as $raw) {
            $s = new DelegateScope($raw, 'production');
            $this->assertSame([], $s->systemIds());
            $this->assertNull($s->effectiveAccess(1, 1));
        }
        $this->assertSame([], DelegateScope::fromJson('{bad json', 'production')->systemIds());
    }
}
