<?php

namespace App\Http\Controllers;

use App\Domain\Oss\OssFileService;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use RuntimeException;

class OssFilesController extends Controller
{
    public function __construct(private OssFileService $service)
    {
    }

    public function store(Request $request): JsonResponse
    {
        [$maxKilobytes, $messages] = $this->ossUploadFileRule($request);
        $fileRules = ['required', 'file', 'bail', 'max:'.$maxKilobytes];
        $typeRule = $this->contractAttachmentTypeRule($request);
        if ($typeRule !== null) {
            $fileRules[] = $typeRule;
        }
        $data = $request->validate([
            'enterprise_id' => 'required|integer|min:1',
            'biz_domain' => 'sometimes|nullable|string|max:64',
            'biz_id' => 'sometimes|nullable|string|max:64',
            'visibility' => 'sometimes|in:private,public',
            'operator_id' => 'sometimes|nullable|integer|min:1',
            'file' => $fileRules,
        ], $messages);

        $created = $this->service->upload($data, $request->file('file'));

        return response()->json($created, 201);
    }

    /**
     * 付款凭证单独 10MB。合同和其他业务保持原来的 20MB。
     *
     * @return array{0: int, 1: array<string, string>}
     */
    private function ossUploadFileRule(Request $request): array
    {
        $bizDomain = $request->input('biz_domain');
        $bizDomain = is_string($bizDomain) ? $bizDomain : '';
        if ($bizDomain === 'company-contract-voucher') {
            return [10240, ['file.max' => '付款凭证大小不能超过 10MB']];
        }
        if ($bizDomain === 'company-contract') {
            return [20480, ['file.max' => '合同附件大小不能超过 20MB']];
        }

        return \App\Support\Jdy2UploadLimit::rule((int) $request->input('enterprise_id', 0)); // jdy2-upload: plan limit
    }

    /**
     * 合同附件和付款凭证按扩展名核对 Fileinfo 识别出的类型。其他业务不走这条规则。
     */
    private function contractAttachmentTypeRule(Request $request): ?Closure
    {
        $bizDomain = $request->input('biz_domain');
        $bizDomain = is_string($bizDomain) ? $bizDomain : '';
        if ($bizDomain !== 'company-contract' && $bizDomain !== 'company-contract-voucher') {
            return null;
        }

        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! $value instanceof UploadedFile || ! $this->contractAttachmentTypeMatches($value)) {
                $fail('文件格式与实际内容不一致，请上传有效的 PDF、JPG、PNG 或 WEBP 文件');
            }
        };
    }

    private function contractAttachmentTypeMatches(UploadedFile $file): bool
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $expected = match ($extension) {
            'pdf' => 'application/pdf',
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => null,
        };
        if ($expected === null) {
            return false;
        }

        $detected = $this->detectedMimeType($file);

        return $detected === $expected;
    }

    /**
     * 读文件内容识别类型。不用 getClientMimeType()，也不用测试替身按文件名返回的 getMimeType()。
     */
    private function detectedMimeType(UploadedFile $file): ?string
    {
        $path = $file->getRealPath();
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            $path = $file->getPathname();
        }
        if (! is_string($path) || $path === '' || ! is_file($path)) {
            return null;
        }

        $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (! is_string($detected) || $detected === '') {
            return null;
        }

        $detected = strtolower(trim(strtok($detected, ';') ?: $detected));

        return $detected === '' ? null : $detected;
    }

    public function show(int $id): JsonResponse
    {
        $detail = $this->service->detail($id);
        if ($detail === null) {
            return response()->json(['message' => 'File not found'], 404);
        }

        return response()->json($detail);
    }

    public function content(int $id): JsonResponse
    {
        $detail = $this->service->detail($id);
        $bizDomain = is_array($detail) && is_string($detail['biz_domain'] ?? null) ? $detail['biz_domain'] : null;
        if ($detail !== null && $this->service->isContractAttachment($bizDomain)) {
            return response()->json(['message' => '合同附件不能匿名读取'], 403);
        }
        if ($detail !== null && $this->service->isApprovalSignature($bizDomain)) {
            return response()->json(['message' => '审批签名不能匿名读取'], 403);
        }

        try {
            $payload = $this->service->contentBase64($id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($payload === null) {
            return response()->json(['message' => 'File not found'], 404);
        }

        return response()->json($payload);
    }

    public function raw(int $id, Request $request)
    {
        $token = (string) config('oss.raw_token');
        $given = (string) $request->header('X-Oss-Raw-Token', '');
        if ($token === '' || ! hash_equals($token, $given)) {
            return response()->json(['message' => '合同附件不能匿名读取'], 403);
        }

        try {
            $file = $this->service->contractBinary($id);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($file === null) {
            return response()->json(['message' => 'File not found'], 404);
        }

        $filename = str_replace(['"', '\\', "\r", "\n"], '', basename($file['filename']));
        if ($filename === '') {
            $filename = 'attachment';
        }

        return response($file['bytes'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => \App\Support\Jdy2OssUploadPolicy::disposition($file['mime']).'; filename="'.$filename.'"', // jdy2-audit: Z-147 raw disposition
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function temporaryUrl(int $id, Request $request): JsonResponse
    {
        $data = $request->validate([
            'ttl_seconds' => 'sometimes|integer|min:60|max:86400',
        ]);

        try {
            $url = $this->service->temporaryUrl($id, (int) ($data['ttl_seconds'] ?? 600));
        } catch (ModelNotFoundException) {
            return response()->json(['message' => 'File not found'], 404);
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['temporary_url' => $url]);
    }

    public function destroy(int $id): JsonResponse
    {
        $record = $this->service->deleteToRecycle($id);

        return response()->json(['id' => $record->id, 'status' => $record->status]);
    }

    public function restore(int $id): JsonResponse
    {
        $record = $this->service->restore($id);

        return response()->json(['id' => $record->id, 'status' => $record->status]);
    }

    public function purge(int $id): JsonResponse
    {
        return response()->json($this->service->purge($id));
    }

    public function recycleBin(Request $request): JsonResponse
    {
        $enterpriseId = (int) $request->query('enterprise_id', 0);
        $limit = (int) $request->query('limit', 50);
        if ($enterpriseId <= 0) {
            return response()->json(['message' => 'enterprise_id is required'], 422);
        }

        return response()->json($this->service->recycleBin($enterpriseId, $limit)->values());
    }

    public function thumbnails(int $id): JsonResponse
    {
        // 占位：先返回已接收，后续由异步任务实际处理缩略图。
        return response()->json([
            'file_id' => $id,
            'accepted' => true,
            'message' => 'Thumbnail job accepted',
        ], 202);
    }
}
