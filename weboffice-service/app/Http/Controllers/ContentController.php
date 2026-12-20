<?php

namespace App\Http\Controllers;

use App\Models\WebOfficeUpload;
use App\WebOffice\DocumentRegistry;
use App\WebOffice\LinkSigner;
use App\WebOffice\OfficeType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * 给 WPS 集群用的签名直链：GET 拉某个版本的字节，PUT 推保存的新字节。
 * 没有用户态，只认 HMAC 签名 + 过期时间（LinkSigner）。
 */
class ContentController extends Controller
{
    public function __construct(
        private readonly DocumentRegistry $registry,
        private readonly LinkSigner $links,
    ) {}

    /** GET /files/{file_id}/content?v=1&exp=…&sig=… */
    public function download(Request $request, string $file_id): BinaryFileResponse|JsonResponse
    {
        $version = (int) $request->query('v', 0);
        if (! $this->links->verify('/files/'.$file_id.'/content', (int) $request->query('exp', 0), ['v' => $version], (string) $request->query('sig', ''))) {
            return response()->json(['message' => 'link expired or invalid'], 403);
        }
        $file = $this->registry->find($file_id);
        $absolute = $this->registry->versionAbsolutePath($file, $version);
        if ($absolute === null) {
            return response()->json(['message' => 'version not found'], 404);
        }

        return response()->file($absolute, [
            'Content-Type' => OfficeType::mime($file->name),
            'Content-Disposition' => 'attachment; filename*=UTF-8\'\''.rawurlencode($file->name),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /** PUT /files/{file_id}/content?u=…&exp=…&sig=…  （三阶段保存里 WPS 推字节） */
    public function upload(Request $request, string $file_id): Response
    {
        $uploadId = (string) $request->query('u', '');
        if (! $this->links->verify('/files/'.$file_id.'/content', (int) $request->query('exp', 0), ['u' => $uploadId], (string) $request->query('sig', ''))) {
            return response()->json(['message' => 'link expired or invalid'], 403);
        }
        $upload = WebOfficeUpload::query()->where('upload_id', $uploadId)->where('file_id', $file_id)->first();
        if ($upload === null || $upload->status !== WebOfficeUpload::PENDING) {
            return response()->json(['message' => 'upload slot not open'], 409);
        }
        $bytes = (string) $request->getContent();
        if ($bytes === '' && $request->hasFile('file')) {
            $bytes = (string) file_get_contents((string) $request->file('file')?->getRealPath());
        }
        $max = (int) config('weboffice.max_file_mb') * 1024 * 1024;
        if ($bytes === '' || strlen($bytes) > $max) {
            return response()->json(['message' => 'empty or too large'], 413);
        }
        $this->registry->receiveUpload($upload, $bytes);

        return response()->json(['ok' => true, 'size' => strlen($bytes), 'sha1' => sha1($bytes)]);
    }
}
