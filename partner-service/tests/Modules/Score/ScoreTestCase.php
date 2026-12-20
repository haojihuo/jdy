<?php

namespace Tests\Modules\Score;

use App\Modules\Score\Services\ServiceLinks;
use App\Modules\Score\Services\Settings;
use Database\Seeders\ScoreSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Core\CoreTestCase;

/**
 * E 测试基类：在 Core 种子之上灌评分种子；billing 违约单接口按 H.md 的应答形状模拟。
 * $this->arrearsOnExecute 控制执行时 billing 返回的欠款（模拟冻结不足挂待缴）。
 */
abstract class ScoreTestCase extends CoreTestCase
{
    protected int $arrearsOnExecute = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ScoreSeeder::class);
        $this->billingHook = function (string $method, string $path, array $body) {
            if ($method === 'POST' && $path === '/penalties') {
                return Http::response(['code' => 'OK', 'data' => ['order_no' => 'PN'.substr(md5((string) $body['idempotency_key']), 0, 8), 'status' => 'FROZEN',
                    'penalty' => ['status' => 'FROZEN', 'frozen_cash_cents' => $body['amount_cents'], 'frozen_typed_cents' => 0, 'arrears_cents' => 0, 'appeal_ends_at' => now()->addDays(7)->toIso8601String()]]]);
            }
            if ($method === 'POST' && preg_match('#^/penalties/[^/]+/execute$#', $path)) {
                return Http::response(['code' => 'OK', 'data' => ['status' => 'EXECUTED', 'penalty' => ['status' => 'EXECUTED', 'arrears_cents' => $this->arrearsOnExecute]]]);
            }
            if ($method === 'POST' && preg_match('#^/penalties/[^/]+/cancel$#', $path)) {
                return Http::response(['code' => 'OK', 'data' => ['status' => 'CANCELLED', 'penalty' => ['status' => 'CANCELLED']]]);
            }

            return null;
        };
    }

    /** 关掉影子期（影子期默认 90 天且从种子时刻起算） */
    protected function endShadow(): void
    {
        app(Settings::class)->put(['shadow_days' => 0]);
        app(Settings::class)->flush();
    }

    protected function flags(int $mid): array
    {
        return (array) json_decode((string) DB::table('pt_memberships')->where('id', $mid)->value('hold_flags'), true);
    }

    /** 建一条「可评价 / 可投诉」的委托服务记录（已有 1 次提交） */
    protected function delegationLink(int $mid, int $clientCompany, string $ref = 'D1'): object
    {
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $id = ServiceLinks::upsert((int) $m->subject_id, $mid, (string) $m->role_type_code, $clientCompany, 'DELEGATION', $ref, 'ACTIVE', now()->subDays(10));
        DB::table('ps_service_links')->where('id', $id)->update(['submissions' => 1]);

        return DB::table('ps_service_links')->where('id', $id)->first();
    }

    protected function ok($res): array
    {
        $res->assertStatus(200);

        return (array) $res->json('data');
    }
}
