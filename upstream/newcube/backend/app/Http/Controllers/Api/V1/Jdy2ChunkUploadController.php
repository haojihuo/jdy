<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;

/**
 * 大文件分片上传的网关入口（overlay 新增文件，路由在 Jdy2DataPlaneGuardServiceProvider）。
 * 正式站前面的 CDN / WAF 会拦十几 MB 以上的请求体，网页和手机端把大文件切成小片从这里传。
 *
 *   POST   /api/v1/oss/uploads                  {filename,size,biz_domain,biz_id,visibility} → {upload_id,part_size,parts}
 *   POST   /api/v1/oss/uploads/{id}/parts/{n}   multipart：part（n 从 1 数）
 *   POST   /api/v1/oss/uploads/{id}/complete    → 与 POST /oss/files 相同的文件记录；可以重复调
 *   DELETE /api/v1/oss/uploads/{id}             放弃
 *
 * 只转发：企业和用户取自登录身份（不信请求体），套餐额度、类型、归属都在 oss-service 判。
 */
class Jdy2ChunkUploadController extends Controller
{
    use ForwardsServiceAuthorization;

    public function store(Request $request): JsonResponse
    {
        $fields = $request->only(['filename', 'size', 'biz_domain', 'biz_id', 'visibility']);

        return $this->forward($request, 30, static fn (PendingRequest $http, string $base) => $http->post($base, $fields));
    }

    public function part(Request $request, string $uploadId, int $n): JsonResponse
    {
        $part = $request->file('part');
        if (! $part instanceof UploadedFile || ! $part->isValid()) {
            return response()->json(['message' => '分片不完整，请重试'], 422);
        }

        return $this->forward($request, 120, static fn (PendingRequest $http, string $base) => $http
            ->attach('part', fopen($part->getRealPath(), 'rb'), 'part.bin')
            ->post($base.'/'.$uploadId.'/parts/'.$n));
    }

    public function complete(Request $request, string $uploadId): JsonResponse
    {
        return $this->forward($request, 290, static fn (PendingRequest $http, string $base) => $http->post($base.'/'.$uploadId.'/complete'));
    }

    public function destroy(Request $request, string $uploadId): JsonResponse
    {
        return $this->forward($request, 30, static fn (PendingRequest $http, string $base) => $http->delete($base.'/'.$uploadId));
    }

    /** @param  callable(PendingRequest, string): ClientResponse  $send */
    private function forward(Request $request, int $timeout, callable $send): JsonResponse
    {
        $context = $this->authContext($request);
        if ($context['company_id'] <= 0 || $context['user_id'] <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => __('api.missing_auth_context')], 401);
        }
        try {
            $r = $send(
                Http::timeout($timeout)->withHeaders($this->tenantContextHeaders($request)),
                rtrim((string) config('atomic.oss_url'), '/').'/api/v1/oss/uploads'
            );
        } catch (ConnectionException) {
            return response()->json(['message' => '文件服务暂时不可用，请稍后重试'], 503);
        }

        return response()->json($r->json(), $r->status());
    }
}
