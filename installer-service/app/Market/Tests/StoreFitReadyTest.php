<?php

namespace App\Market\Tests;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StoreFitReadyTest extends TestCase
{
    private function probe(array|int $docgen, array $flow = ["used" => 0, "external_sources" => 0]): int
    {
        config(["installer_market.billing.token" => "fit-test", "installer_market.services.docgen" => ["url" => "http://docgen.test", "token" => "t"], "installer_market.services.datafactory" => ["url" => "http://df.test", "token" => "t"]]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(["*docgen/usage*" => is_int($docgen) ? Http::response([], $docgen) : Http::response(["code" => "OK", "data" => $docgen]), "*datafactory/usage*" => Http::response(["code" => "OK", "data" => $flow])]);

        return $this->withoutMockingConsoleOutput()->artisan("installer:store-fit-ready", ["--company" => 9]);
    }

    public function test_only_passes_when_docgen_really_blocks_own_rules(): void
    {
        $this->assertSame(1, $this->probe(404));                                                              // 老版本没有这个接口
        $this->assertSame(1, $this->probe(["used" => 0]));                                                    // 有数量、没有拦截
        $this->assertSame(1, $this->probe(["used" => 0, "can_create" => true, "reason" => null]));           // 没拦住
        $ok = ["used" => 0, "can_create" => false, "reason" => "PLAN"];
        $this->assertSame(1, $this->probe($ok, ["used" => 0]));                                               // 数据工厂老版本
        $this->assertSame(1, $this->probe($ok, ["used" => 0, "external_sources" => 1]));
        $this->assertSame(1, $this->probe($ok, ["used" => 0, "external_sources" => null]));
        $this->assertSame(0, $this->probe(["used" => 0, "can_create" => false, "reason" => "PLAN"]));
        $this->assertStringContainsString("READY=".substr(hash_hmac("sha256", "store-fit:".intdiv(time(), 1800), "fit-test"), 0, 24), \Illuminate\Support\Facades\Artisan::output());
    }
}
