<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（审计 Z-114）：公开建单接口 POST /forms/instances 的防重复键。
 *
 * 原来同一个请求发两次就是两条数据、两个流水号、两条审批、两次消息推送；前端主页面有按钮防抖，
 * 但网络重发、脚本、移动端都没有后端兜底。
 *
 * 用法（可选，不带就和原来一样）：请求头 Idempotency-Key: <一次提交生成一个，8~128 个可见字符>。
 * 同一个企业、同一个人、同一个键只会建出一条记录；再来时直接返回第一次的结果（200，带 replayed=true）。
 * 第一次还没处理完时返回 409（IDEMPOTENCY_IN_PROGRESS）；第一次失败会撤掉占位，同一个键可以重试。
 *
 * 复用单据生成已有的占位表 docgen_idempotency（本服务主库，唯一索引 company_id + idem_key）；
 * 键加前缀 pub:<用户号>: 再取摘要，和单据生成自己的键不会撞。表还没建（迁移没跑）时不拦，照常建单。
 */
class Jdy2InstanceIdempotency
{
    private const TABLE = 'docgen_idempotency';

    public function handle(Request $request, Closure $next): Response
    {
        $rawKey = trim((string) $request->headers->get('Idempotency-Key', ''));
        if ($rawKey === '') {
            return $next($request);
        }
        if (strlen($rawKey) < 8 || strlen($rawKey) > 128 || preg_match('/^[\x21-\x7E]+$/', $rawKey) !== 1) {
            return response()->json([
                'code' => 'IDEMPOTENCY_KEY_INVALID',
                'message' => 'Idempotency-Key must be 8-128 visible ASCII characters',
            ], 422);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0) {
            return $next($request);
        }
        $idemKey = 'pub:'.$userId.':'.sha1($rawKey);

        $rowId = null;
        try {
            $rowId = DB::table(self::TABLE)->insertGetId([
                'company_id' => $companyId,
                'idem_key' => $idemKey,
                'state' => 'pending',
                'system_id' => max(0, (int) $request->headers->get('X-System-Id', 0)),
                'definition_id' => max(0, (int) $request->input('definition_id', 0)),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            if (! $this->isDuplicate($e)) {
                // 占位表不可用（没建、库抖动）：防重复只是兜底，不能因为它让建单失败
                Log::warning('forms.idempotency_unavailable', ['error' => $e->getMessage()]);

                return $next($request);
            }
        }

        if ($rowId === null) {
            return $this->replay($companyId, $idemKey);
        }

        try {
            $response = $next($request);
        } catch (\Throwable $e) {
            DB::table(self::TABLE)->where('id', $rowId)->delete();
            throw $e;
        }

        $body = $response instanceof JsonResponse ? $response->getData(true) : null;
        if ($response->getStatusCode() >= 200 && $response->getStatusCode() < 300 && is_array($body)) {
            // 这一步和建单之间进程死掉，占位会一直是 pending；同一个键再来时回 IDEMPOTENCY_UNCERTAIN，由人确认
            DB::table(self::TABLE)->where('id', $rowId)->update([
                'state' => 'done',
                'mongo_instance_id' => substr((string) ($body['mongo_instance_id'] ?? ''), 0, 24) ?: null,
                'result' => json_encode($body, JSON_UNESCAPED_UNICODE),
                'updated_at' => now(),
            ]);
        } else {
            // 没建成：撤掉占位，同一个键可以再试
            DB::table(self::TABLE)->where('id', $rowId)->delete();
        }

        return $response;
    }

    private function replay(int $companyId, string $idemKey): JsonResponse
    {
        $row = DB::table(self::TABLE)->where('company_id', $companyId)->where('idem_key', $idemKey)->first();
        if ($row === null) {
            // 刚才还撞了唯一索引，现在没了：第一次失败把占位撤了。让调用方重试。
            return response()->json(['code' => 'IDEMPOTENCY_RETRY', 'message' => '上一次提交没有成功，请重试'], 409);
        }
        if ((string) $row->state === 'done') {
            $result = json_decode((string) ($row->result ?? ''), true);
            $result = is_array($result) ? $result : ['mongo_instance_id' => (string) $row->mongo_instance_id];

            return response()->json(['replayed' => true] + $result, 200);
        }

        $age = max(0, now()->getTimestamp() - (int) strtotime((string) $row->updated_at));
        $stale = $age > (int) config('jdy2_audit.idempotency_pending_stale_seconds', 120);

        return response()->json([
            'code' => $stale ? 'IDEMPOTENCY_UNCERTAIN' : 'IDEMPOTENCY_IN_PROGRESS',
            'message' => $stale
                ? '上一次提交没有正常结束，是否已经保存不确定，请到列表里核对后再操作'
                : '相同的提交正在处理中，请稍候',
            'pending_seconds' => $age,
        ], 409);
    }

    private function isDuplicate(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000' || (int) ($e->errorInfo[1] ?? 0) === 1062;
    }
}
