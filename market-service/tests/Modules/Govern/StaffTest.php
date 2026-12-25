<?php

namespace Tests\Modules\Govern;

use App\Modules\Core\Services\PlatformStaff;
use App\Support\MarketException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 问网关「这个人还在不在职」：只有明确说不在才算不在，别的都是「查不到」（契约 61 §3） */
final class StaffTest extends TestCase
{
    public function test_only_a_clear_answer_counts(): void
    {
        config(['market.gateway.url' => 'http://gw.test']);
        $ask = function (mixed $reply): bool|string {
            Http::swap(new \Illuminate\Http\Client\Factory);
            Http::fake(fn () => $reply instanceof \Throwable ? throw $reply : (is_array($reply) ? Http::response(...$reply) : $reply));
            try {
                return (new PlatformStaff)->active(5, 1);
            } catch (MarketException $e) {
                return $e->status.' '.$e->errorCode;
            }
        };
        $ok = fn (array $d) => [['code' => 'OK', 'data' => $d + ['user_id' => 5]], 200];
        $this->assertTrue($ask($ok(['active' => true])));
        $this->assertFalse($ask($ok(['active' => false, 'reason' => 'LEFT'])));
        $no = '503 UPSTREAM_UNAVAILABLE';
        foreach ([[['message' => 'Not Found'], 404], [['message' => 'x'], 403], ['', 500], ['<html>', 200], $ok([]), $ok(['active' => 'yes']), $ok(['active' => 1]), $ok(['user_id' => 6, 'active' => true]), new ConnectionException('x')] as $i => $r) {
            $this->assertSame($no, $ask($r), '第 '.$i.' 种');
        }
        config(['market.gateway.url' => '']);
        $this->assertSame($no, $ask($ok(['active' => true])));
        $this->assertFalse((new PlatformStaff)->active(0, 1));
    }
}
