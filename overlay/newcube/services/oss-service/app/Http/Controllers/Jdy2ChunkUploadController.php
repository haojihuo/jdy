<?php

namespace App\Http\Controllers;

use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\StorageQuota;
use App\Support\Jdy2ChunkUploads;
use App\Support\Jdy2OssUploadPolicy;
use App\Support\Jdy2UploadLimit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * 大文件分片上传（overlay 新增文件，路由在 Jdy2OssGuardServiceProvider）：开始 → 逐片传 → 完成。
 * 企业和用户只认网关带来的 X-Company-Id / X-User-Id，不看请求体。
 * 收齐后走和 POST /oss/files 同一套检查（类型策略、套餐额度、控制器自己的校验）和同一个落盘方法，返回同样的文件记录。
 */
class Jdy2ChunkUploadController extends Controller
{
    public function store(Request $request): Response
    {
        [$companyId, $userId] = $this->identity($request);
        $data = $request->validate([
            'filename' => 'required|string|max:255',
            'size' => 'required|integer|min:1',
            'biz_domain' => 'sometimes|nullable|string|max:64',
            'biz_id' => 'sometimes|nullable|string|max:64',
            'visibility' => 'sometimes|in:private,public',
        ]);
        $size = (int) $data['size'];
        if (($denied = Jdy2OssUploadPolicy::checkName($data['filename'])) !== null) {
            return $denied;
        }

        // 先判额度再收文件：不用等几百 MB 传完才知道超限。完成时还会再判一次
        $stat = Jdy2ChunkUploads::sweep($companyId, $userId);
        try {
            StorageQuota::checkBytes($size, $companyId, $userId, $stat['company_bytes']);
        } catch (BillingDenied $e) {
            return $e->render();
        }
        $maxMb = $this->maxMegabytes((string) ($data['biz_domain'] ?? ''), $companyId);
        if ($size > $maxMb * 1048576) {
            return $this->fail(422, '单个文件不能超过 '.$maxMb.'MB');
        }
        if ($stat['user'] >= (int) config('jdy2_oss.chunk_max_per_user', 30)) {
            return $this->fail(429, '同时上传的文件太多，请等前面的传完再试');
        }
        // 传的时候占一份，完成落盘时再占一份；别人已经申报、还没写完的也要算上
        $free = @disk_free_space(Jdy2ChunkUploads::root());
        $reserve = max(0, (int) config('jdy2_oss.chunk_reserve_free_mb', 5120)) * 1048576;
        if ($free !== false && $free - $stat['all_bytes'] - 2 * $size < $reserve) {
            return $this->fail(503, '服务器存储空间不足，暂时不能上传大文件');
        }

        $meta = Jdy2ChunkUploads::create([
            'enterprise_id' => $companyId,
            'user_id' => $userId,
            'filename' => $data['filename'],
            'size' => $size,
            'biz_domain' => $data['biz_domain'] ?? null,
            'biz_id' => $data['biz_id'] ?? null,
            'visibility' => $data['visibility'] ?? 'private',
        ]);

        return response()->json(['upload_id' => $meta['id'], 'part_size' => $meta['part_bytes'], 'parts' => $meta['parts']], 201);
    }

    public function part(Request $request, string $uploadId, int $n): Response
    {
        $meta = $this->session($request, $uploadId);
        if ($meta === null) {
            return $this->gone();
        }
        if (isset($meta['result'])) {
            return response()->json(['part' => $n]);
        }
        $part = $request->file('part');
        if ($n < 1 || $n > $meta['parts'] || ! $part instanceof \Illuminate\Http\UploadedFile || ! $part->isValid()
            || (int) $part->getSize() !== Jdy2ChunkUploads::expectedBytes($meta, $n)) {
            return $this->fail(422, '分片不完整，请重试');
        }
        Jdy2ChunkUploads::writePart($meta, $n, $part);

        return response()->json(['part' => $n]);
    }

    public function complete(Request $request, string $uploadId): Response
    {
        if ($this->session($request, $uploadId) === null) {
            return $this->gone();
        }

        return Jdy2ChunkUploads::exclusively($uploadId, function (array $meta): Response {
            if (isset($meta['result'])) {
                return response()->json($meta['result'], 201);
            }
            $missing = Jdy2ChunkUploads::missing($meta);
            if ($missing !== []) {
                return response()->json(['message' => '文件还没有传完整', 'missing' => array_slice($missing, 0, 200)], 409);
            }

            $response = $this->storeWhole($meta);
            if ($response->getStatusCode() === 201) {
                Jdy2ChunkUploads::finish($meta, (array) json_decode((string) $response->getContent(), true));
            } else {
                // 类型不允许、额度不够：重试也不会成功，文件不留
                Jdy2ChunkUploads::delete($meta['id']);
            }

            return $response;
        }) ?? $this->gone();
    }

    public function destroy(Request $request, string $uploadId): Response
    {
        if ($this->session($request, $uploadId) !== null) {
            Jdy2ChunkUploads::delete($uploadId);
        }

        return response()->json(['deleted' => true]);
    }

    /** 与 POST /oss/files 同一套检查，顺序也一致：类型策略 → 套餐额度 → 控制器校验并落盘 */
    private function storeWhole(array $meta): Response
    {
        $file = Jdy2ChunkUploads::asUploadedFile($meta);
        if ((int) $file->getSize() !== $meta['size']) {
            return $this->fail(422, '文件没有传完整，请重新上传');
        }
        if (($denied = Jdy2OssUploadPolicy::check($file, $meta['enterprise_id'], $meta['biz_domain'])) !== null) {
            return $denied;
        }
        try {
            StorageQuota::check($file, $meta['enterprise_id'], $meta['user_id']);
        } catch (BillingDenied $e) {
            return $e->render();
        }
        $fields = array_filter([
            'enterprise_id' => $meta['enterprise_id'],
            'operator_id' => $meta['user_id'],
            'biz_domain' => $meta['biz_domain'],
            'biz_id' => $meta['biz_id'],
            'visibility' => $meta['visibility'],
        ], static fn ($v): bool => $v !== null);
        $whole = Request::create('/api/v1/oss/files', 'POST', $fields, [], ['file' => $file], ['HTTP_ACCEPT' => 'application/json']);
        try {
            return app(OssFilesController::class)->store($whole);
        } catch (ValidationException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }
    }

    private function maxMegabytes(string $bizDomain, int $companyId): int
    {
        return match ($bizDomain) {
            'company-contract-voucher' => 10,
            'company-contract' => 20,
            default => Jdy2UploadLimit::megabytes($companyId),
        };
    }

    private function session(Request $request, string $uploadId): ?array
    {
        return Jdy2ChunkUploads::find($uploadId, ...$this->identity($request));
    }

    /** @return array{0: int, 1: int} */
    private function identity(Request $request): array
    {
        $ids = [(int) $request->headers->get('X-Company-Id', 0), (int) $request->headers->get('X-User-Id', 0)];
        abort_if($ids[0] <= 0 || $ids[1] <= 0, 403, 'Forbidden');

        return $ids;
    }

    private function gone(): JsonResponse
    {
        return $this->fail(404, '上传已过期，请重新上传');
    }

    private function fail(int $status, string $message): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => ['file' => [$message]]], $status);
    }
}
