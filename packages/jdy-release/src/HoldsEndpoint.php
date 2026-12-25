<?php

declare(strict_types=1);

namespace Jdy2\Release;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * GET …/release-holds/{cid}：计费在停用、清除一家企业之前来问还有没有没办完的事（契约 product/67 §6）。只读，只回数量。
 *
 * 查询出错一律回 503，绝不回 0；不认识的状态要算没办完，所以各服务的查询都写成「不在已办完的状态里」。
 */
abstract class HoldsEndpoint
{
    /** @return array<string, int> 这个服务要回的每一项都要有 */
    abstract protected function counts(int $companyId): array;

    public function __invoke(Request $request, string $cid): JsonResponse
    {
        $expected = (string) config('release_holds.token', '');
        $given = (string) $request->headers->get('X-Release-Holds-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return self::json(403, 'INTERNAL_TOKEN_REQUIRED', '需要内部口令');
        }
        try {
            $counts = $this->counts((int) $cid);
            foreach ($counts as $n) {
                if (! is_int($n) || $n < 0) {
                    throw new RuntimeException('bad count');
                }
            }
        } catch (Throwable $e) {
            report($e);

            return self::json(503, 'RELEASE_HOLDS_UNAVAILABLE', '暂时查不到');
        }

        return self::json(200, 'OK', 'ok', ['company_id' => (int) $cid, 'counts' => $counts]);
    }

    /** @param array<string, mixed>|null $data */
    private static function json(int $status, string $code, string $message, ?array $data = null): JsonResponse
    {
        return new JsonResponse(['code' => $code, 'message' => $message, 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
