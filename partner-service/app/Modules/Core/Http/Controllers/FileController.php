<?php

namespace App\Modules\Core\Http\Controllers;

use App\Modules\Core\Services\PartnerFiles;
use App\Support\Api;
use App\Support\PartnerException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 文件代理：GET /files/{ossFileId}（?download=1、?watermark=1）；POST /files 登记本企业文件的可见范围 */
class FileController extends CoreController
{
    public function __construct(private readonly PartnerFiles $files) {}

    public function show(Request $request, int $id): Response
    {
        return $this->files->serve($id, $this->cid($request), $this->isPlatform($request), $request->boolean('watermark'), $request->boolean('download'), $this->uid($request), $request->ip());
    }

    public function store(Request $request): JsonResponse
    {
        $this->staff($request);
        $data = $request->validate([
            'oss_file_id' => 'required|integer|min:1',
            'scope' => 'required|string|in:PRIVATE,PROFILE,SHARED',
            'ref_type' => 'nullable|string|max:32',
            'ref_id' => 'nullable|string|max:64',
        ]);
        $d = $this->files->decide((int) $data['oss_file_id'], $this->cid($request), false);
        if ($d['owner_company_id'] !== $this->cid($request)) {
            throw new PartnerException('FILE_FORBIDDEN', '只能登记本企业的文件', 403);
        }
        if ($data['scope'] === 'SHARED') {
            throw PartnerException::validation(['scope' => ['共享给指定企业由业务模块登记']]);
        }
        $subject = $request->attributes->get('partner_subject');
        $this->files->register((int) $data['oss_file_id'], $this->cid($request), $data['scope'], $data['ref_type'] ?? null, $data['ref_id'] ?? null, null, $subject['id'] ?? null, $this->uid($request));

        return Api::ok(null, 'ok', 201);
    }
}
