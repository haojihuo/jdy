<?php

namespace App\Http\Controllers;

use App\Models\OssFile;
use Illuminate\Http\JsonResponse;

/**
 * jdy2 审计修复 Z-017（overlay 新增文件）：文件归属查询，供网关 Jdy2OssGuard 在放行按 id 的操作前核对企业。
 *
 * 只回归属、业务域和状态，不回文件名、地址这些内容；回收站里的文件也查得到（上游详情接口查不到，恢复 / 物理删除没法判归属）。
 * 文件不存在时回 200 + found=false，这样网关能把「文件不存在」和「oss 侧 overlay 没部署（路由 404）」分开。
 * 路由在 /internal/ 下，口令校验见 Jdy2OssServiceGuard；网关没有对外暴露这条路径。
 */
class Jdy2OssOwnerController extends Controller
{
    public function show(int $id): JsonResponse
    {
        $record = OssFile::query()->withTrashed()->find($id, ['id', 'enterprise_id', 'biz_domain', 'status', 'deleted_at']);
        if ($record === null) {
            return response()->json(['found' => false]);
        }

        return response()->json([
            'found' => true,
            'id' => (int) $record->id,
            'enterprise_id' => (int) $record->enterprise_id,
            // 业务域：网关据此判断「平台方只读认证材料」的出口（R3-03），不含文件名、地址
            'biz_domain' => $record->biz_domain !== null ? (string) $record->biz_domain : null,
            'status' => (string) $record->status,
            'trashed' => $record->deleted_at !== null,
        ]);
    }
}
