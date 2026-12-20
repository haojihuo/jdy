<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use App\LowCode\OssEngine\OssFileService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class OssEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    public function __construct(private OssFileService $service)
    {
    }

    public function store(Request $request)
    {
        $context = $this->authContext($request);
        if ($context['company_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        [$maxKilobytes, $messages] = $this->ossUploadFileRule($request);
        $fileRules = ['required', 'file', 'bail', 'max:'.$maxKilobytes];
        $typeRule = $this->contractAttachmentTypeRule($request);
        if ($typeRule !== null) {
            $fileRules[] = $typeRule;
        }
        $data = $request->validate([
            'biz_domain' => 'sometimes|nullable|string|max:64',
            'biz_id' => 'sometimes|nullable|string|max:64',
            'visibility' => 'sometimes|in:private,public',
            'file' => $fileRules,
        ], $messages);

        $data['enterprise_id'] = $context['company_id'];
        if ($context['user_id'] > 0) {
            $data['operator_id'] = $context['user_id'];
        }

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(290) // jdy2-upload: stream
                ->attach('file', fopen($request->file('file')->getRealPath(), 'rb'), $request->file('file')->getClientOriginalName())
                ->post(config('atomic.oss_url') . '/api/v1/oss/files', collect($data)->except(['file'])->all());

            return response()->json($r->json(), $r->status());
        }

        return response()->json($this->service->upload($data, $request->file('file')), 201);
    }

    /**
     * 付款凭证单独 10MB。合同和其他业务保持原来的 20MB，避免收紧公共上传接口。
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

        return \App\Support\Jdy2\UploadLimit::rule(); // jdy2-upload: platform cap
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

    public function show(int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->get(config('atomic.oss_url') . '/api/v1/oss/files/' . $id);

            return response()->json($r->json(), $r->status());
        }

        $detail = $this->service->detail($id);
        if ($detail === null) {
            return response()->json(['message' => 'File not found'], 404);
        }

        return response()->json($detail);
    }

    public function raw(int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(30)
                ->withHeaders([
                    'X-Oss-Raw-Token' => (string) config('oss.raw_token'),
                    'Accept' => '*/*',
                ])
                ->get(rtrim((string) config('atomic.oss_url'), '/').'/api/v1/oss/files/'.$id.'/raw');

            $type = $r->header('Content-Type');
            $type = is_array($type) ? (string) ($type[0] ?? '') : (string) $type;
            if ($type === '') {
                $type = $r->successful() ? 'application/octet-stream' : 'application/json';
            }

            $headers = [
                'Content-Type' => $type,
                'Cache-Control' => 'private, no-store',
            ];
            $disposition = $r->header('Content-Disposition');
            $disposition = is_array($disposition) ? (string) ($disposition[0] ?? '') : (string) $disposition;
            if ($disposition !== '') {
                $headers['Content-Disposition'] = $disposition;
            }

            return response($r->body(), $r->status(), $headers);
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
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function temporaryUrl(int $id, Request $request)
    {
        $data = $request->validate([
            'ttl_seconds' => 'sometimes|integer|min:60|max:86400',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.oss_url') . '/api/v1/oss/files/' . $id . '/temporary-url', $data);

            return response()->json($r->json(), $r->status());
        }

        $url = $this->service->temporaryUrl($id, (int) ($data['ttl_seconds'] ?? 600));
        if ($url === null) {
            return response()->json(['message' => 'File not found'], 404);
        }

        return response()->json(['temporary_url' => $url]);
    }

    public function destroy(int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->delete(config('atomic.oss_url') . '/api/v1/oss/files/' . $id);

            return response()->json($r->json(), $r->status());
        }

        $record = $this->service->deleteToRecycle($id);
        if ($record === null) {
            return response()->json(['message' => 'File not found'], 404);
        }

        return response()->json(['id' => $record->id, 'status' => $record->status]);
    }

    public function restore(int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.oss_url') . '/api/v1/oss/files/' . $id . '/restore');

            return response()->json($r->json(), $r->status());
        }

        $record = $this->service->restore($id);
        if ($record === null) {
            return response()->json(['message' => 'File not found'], 404);
        }

        return response()->json(['id' => $record->id, 'status' => $record->status]);
    }

    public function purge(int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.oss_url') . '/api/v1/oss/files/' . $id . '/purge');

            return response()->json($r->json(), $r->status());
        }

        $result = $this->service->purge($id);
        if ($result === null) {
            return response()->json(['message' => 'File not found'], 404);
        }

        return response()->json($result);
    }

    public function recycleBin(Request $request)
    {
        $context = $this->authContext($request);
        if ($context['company_id'] <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        $limit = (int) $request->query('limit', 50);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->get(config('atomic.oss_url') . '/api/v1/oss/recycle-bin', [
                'enterprise_id' => $context['company_id'],
                'limit' => $limit,
            ]);

            return response()->json($r->json(), $r->status());
        }

        return response()->json($this->service->recycleBin($context['company_id'], $limit)->values());
    }

    public function thumbnails(int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.oss_url') . '/api/v1/oss/files/' . $id . '/thumbnails');

            return response()->json($r->json(), $r->status());
        }

        return response()->json([
            'file_id' => $id,
            'accepted' => true,
            'message' => 'Thumbnail job accepted',
        ], 202);
    }
}
