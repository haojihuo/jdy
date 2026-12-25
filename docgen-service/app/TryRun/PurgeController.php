<?php

namespace App\TryRun;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 拆试用间时，清这一间留在公共库里的行。
 *
 * 删之前问企业服务的登记表：企业号、委托号要和登记的一致，委托号在试用的号段里，状态是正在拆或已拆。
 * 问不到、答得不对，一律不删。只删 Tables 里写死的表，只按这一家的企业号删；一个事务，要么全清要么不动。可以重复调。
 */
class PurgeController
{
    private const DELEGATION_MIN = 8800000001;

    private const DELEGATION_MAX = 8800499000;

    public function __invoke(Request $request, int $companyId): JsonResponse
    {
        $delegationId = (int) $request->input('delegation_id');
        if ($delegationId < self::DELEGATION_MIN || $delegationId > self::DELEGATION_MAX) {
            return $this->refuse($companyId, 'delegation_out_of_range');
        }
        try {
            $r = Http::timeout(5)->connectTimeout(3)->acceptJson()->withHeaders(['X-Internal-Service-Token' => (string) config('docgen.internal_service_token')])
                ->get(rtrim((string) config('docgen.company_url'), '/').'/api/v1/internal/jdy2/sandbox-companies/'.$companyId);
        } catch (Throwable) {
            return $this->refuse($companyId, 'registry_unreachable', 503);
        }
        if (! $r->successful()) {
            return $this->refuse($companyId, 'registry_'.$r->status(), $r->status() === 404 ? 409 : 503);
        }
        if ($r->json('data.company_id') !== $companyId || $r->json('data.delegation_id') !== $delegationId
            || ! in_array($r->json('data.status'), ['destroying', 'destroyed'], true)) {
            return $this->refuse($companyId, 'not_this_room');
        }

        try {
            $this->forgetImports($companyId);
            $deleted = DB::transaction(static fn (): array => Tables::delete($companyId));
            $left = Tables::count($companyId);
        } catch (Blocked $e) {
            Log::critical('tryrun.purge_blocked', ['company_id' => $companyId, 'blocked' => $e->tables]);

            return response()->json(['code' => 'TRYRUN_PURGE_BLOCKED', 'message' => '有别处的数据还指着这一间，一行都没删，要人看：'.$e->text(), 'data' => ['blocked' => $e->tables]], 409);
        } catch (Throwable $e) {
            Log::error('tryrun.purge_failed', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            return response()->json(['code' => 'TRYRUN_PURGE_FAILED', 'message' => '没清成，可以重试', 'data' => null], 503);
        }
        Log::notice('tryrun.purged', ['company_id' => $companyId, 'deleted' => array_filter($deleted), 'left' => $left]);

        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => ['deleted' => array_sum($deleted), 'left' => (object) $left]]);
    }

    /**
     * 导入规则时留下的防重复记录存在缓存里、没有过期时间，一起清。键由规则自带的记号算出来，所以要赶在删规则之前。
     * 后面整批退回也不要紧：记号还在规则里，平台自己认得。
     */
    private function forgetImports(int $companyId): void
    {
        foreach (DB::table('dg_rules')->where('company_id', $companyId)->pluck('config') as $config) {
            $idem = json_decode((string) $config, true)['_market']['idem'] ?? null;
            if (is_string($idem) && $idem !== '') {
                Cache::forget('docgen:market:import:'.$companyId.':'.$idem); // 和 MarketRulesController::idemKey 一致
            }
        }
    }

    private function refuse(int $companyId, string $why, int $status = 409): JsonResponse
    {
        Log::warning('tryrun.purge_refused', ['company_id' => $companyId, 'why' => $why]);

        return response()->json(['code' => 'TRYRUN_PURGE_REFUSED', 'message' => '不是正在拆的试用间，没有删', 'data' => null], $status);
    }
}
