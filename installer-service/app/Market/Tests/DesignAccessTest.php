<?php

namespace App\Market\Tests;

use App\Market\Services\InstallService;
use App\Support\InstallerException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * ME（MD 复核 S3）：往已有系统里装（into_system / onto_form）要核操作人对目标系统的设计权（company-service designable，fail-closed）；
 * 审核 / 试装沙箱不核；预检没带操作人时只做结构检查。
 */
final class DesignAccessTest extends MarketTestBase
{
    private function sys(): int
    {
        return (int) $this->tenants->db(self::TGT)->select('SELECT id FROM system_apps ORDER BY id LIMIT 1')[0]['id'];
    }

    private function guard(?int $op, bool $sandbox = false): ?string
    {
        try {
            app(InstallService::class)->guardTarget(self::TGT, 'into_system', ['system_id' => $this->sys()], $op, $sandbox);

            return null;
        } catch (InstallerException $e) {
            return $e->errorCode.'|'.$e->status;
        }
    }

    public function test_designer_passes_others_are_refused(): void
    {
        $sys = $this->sys();
        Http::fake(['company.test/api/v1/system-apps/designable' => Http::sequence()
            ->push([['id' => $sys, 'name' => 'x']])          // 能设计
            ->push([['id' => $sys + 100, 'name' => 'y']])    // 只能设计别的系统
            ->push(['code' => 'FORBIDDEN'], 403)              // 一个都不能设计
            ->push(['message' => 'boom'], 500)]);              // 查不了
        $this->assertNull($this->guard(7));
        $this->assertSame('STAFF_FORBIDDEN|403', $this->guard(7));
        $this->assertSame('STAFF_FORBIDDEN|403', $this->guard(7));
        $this->assertSame('UPSTREAM_UNAVAILABLE|503', $this->guard(7));
        Http::assertSent(fn (Request $r) => $r->header('X-Company-Id') === [(string) self::TGT] && $r->header('X-User-Id') === ['7']);
    }

    public function test_no_operator_is_refused_sandbox_and_precheck_without_user_skip(): void
    {
        Http::fake();
        $this->assertSame('STAFF_FORBIDDEN|403', $this->guard(0));   // 正式安装没操作人：拒
        $this->assertNull($this->guard(0, true));                    // 审核 / 试装沙箱：不核
        $this->assertNull($this->guard(null));                       // 预检没带 user_id：只做结构检查
        Http::assertNothingSent();
    }
}
