<?php

namespace App\Market\Tests;

use App\Market\Ports\HttpDocgenPort;
use App\Market\Ports\PortContext;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * K1：审核沙箱试装 / 撤装（PortContext userId=0）启用单据转换规则时，docgen 要求 X-User-Id → 用系统操作人；
 * 客户企业里的安装仍带真实操作人。
 */
final class K1DocgenOperatorTest extends TestCase
{
    public function test_sandbox_writes_use_system_operator(): void
    {
        config(['installer_market.services.docgen' => ['url' => 'http://docgen.test', 'token' => 'dg-tok'], 'installer_market.system_operator_id' => 7]);
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => []])]);

        (new HttpDocgenPort(new PortContext(900, 0, 1, null, true)))->setEnabled(5, true);
        Http::assertSent(fn ($r) => $r->hasHeader('X-User-Id', '7') && $r->hasHeader('X-Company-Id', '900'));

        (new HttpDocgenPort(new PortContext(2, 42, 2)))->setEnabled(6, true);
        Http::assertSent(fn ($r) => $r['id'] === 6 && $r->hasHeader('X-User-Id', '42'));
    }
}
