<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\LowCode\Metadata\EntityMetadataService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 元数据网关控制器。
 * remote 模式转发 metadata-service，local 模式走进程内 LowCode 服务。
 */
class MetadataController extends Controller
{
    /**
     * 注入元数据服务实例。
     */
    public function __construct(
        private readonly EntityMetadataService $metadata
    ) {}

    /**
     * 获取实体元数据列表。
     */
    public function entities()
    {
        // 统一由网关对外暴露接口，remote 下仅做透明代理。
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->get(config('atomic.metadata_url').'/api/v1/metadata/entities');

            return response()->json($r->json(), $r->status());
        }

        return response()->json(['data' => $this->metadata->listEntities()]);
    }

    /**
     * 注册新的实体元数据。
     */
    public function storeEntity(Request $request)
    {
        // 网关层仅校验契约，不承载领域规则。
        $payload = $request->validate([
            'key' => 'required|string',
            'title' => 'required|string',
            'storage' => 'required|string|in:mysql,mongodb',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.metadata_url').'/api/v1/metadata/entities', $payload);

            return response()->json($r->json(), $r->status());
        }

        return response()->json($this->metadata->registerEntity($payload));
    }
}
