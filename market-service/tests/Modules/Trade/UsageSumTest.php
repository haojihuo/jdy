<?php

namespace Tests\Modules\Trade;

use App\Modules\License\Services\InstallFailure;
use App\Modules\Trade\Services\UsageSum;
use PHPUnit\Framework\TestCase;

class UsageSumTest extends TestCase
{
    private function u(int $rules, int $forms, bool $ok = true): array
    {
        return ['ok' => $ok, 'plan' => '企业免费版', 'missing' => [], 'advice' => null, 'rows' => [
            ['key' => 'max_docgen_rules', 'name' => '自动生成规则', 'unit' => '条', 'per_app' => false, 'need' => $rules, 'used' => 5, 'limit' => 21, 'remain' => 16, 'ok' => $ok, 'short' => 0],
            ['key' => 'max_forms_per_system', 'name' => '表单', 'unit' => '张', 'per_app' => true, 'need' => $forms, 'used' => 0, 'limit' => 15, 'remain' => 15, 'ok' => true, 'short' => 0]]];
    }

    public function test_each_fits_but_together_they_do_not(): void
    {
        $a = [$this->u(10, 15), $this->u(8, 12)];
        $s = UsageSum::of($a);
        $rows = array_column($s['rows'], null, 'key');
        $this->assertSame([false, 18, 2, 15, true], [$s['ok'], $rows['max_docgen_rules']['need'], $rows['max_docgen_rules']['short'], $rows['max_forms_per_system']['need'], $rows['max_forms_per_system']['ok']]);
        $this->assertStringContainsString('还差 2 条', UsageSum::extraItems($a, $s)[0]['msg']);
        $this->assertNull(UsageSum::of([]));
        $this->assertTrue(UsageSum::of([$this->u(10, 15)])['ok']);
    }

    public function test_shortage_text_reaches_the_customer_as_is(): void
    {
        $m = '装不下：应用要 1 个，「企业免费版」最多 2 个，已用 2 个，还差 1 个。需要升级到「企业基础版」才能装。';
        $this->assertSame($m, InstallFailure::explain($m));
        $this->assertTrue(InstallFailure::needsCustomer($m));
    }
}
