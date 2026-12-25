<?php

namespace App\Http\Controllers;

use App\Models\OssFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
        $record = OssFile::query()->withTrashed()->find($id);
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
            // 以下给网关判到人（Jdy2FileGuard，S06-1 / S06-4）
            'created_by' => $record->created_by !== null ? (int) $record->created_by : null,
            'mime_type' => $record->mime_type,
            'object_key' => $record->driver === 'object' ? null : $record->object_key,
            'used' => ! array_key_exists('jdy2_used_at', $record->getAttributes()) || $record->jdy2_used_at !== null, // 迁移没跑时当作已引用
            'public_base' => rtrim((string) config('filesystems.disks.public.url'), '/'),
        ]);
    }

    /** 业务数据保存前由网关调：这些文件被引用了，之后不能从文件接口删。记过的不重复写。 */
    public function markUsed(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enterprise_id' => 'required|integer|min:1',
            'keys' => 'sometimes|array|max:1000', 'keys.*' => 'string|max:1024',
            'ids' => 'sometimes|array|max:200', 'ids.*' => 'integer|min:1',
        ]);
        $n = 0;
        foreach (['object_key' => $data['keys'] ?? [], 'id' => $data['ids'] ?? []] as $column => $values) {
            foreach (array_chunk($values, 200) as $chunk) {
                $n += OssFile::query()->withTrashed()->where('enterprise_id', $data['enterprise_id'])->whereNull('jdy2_used_at')
                    ->whereIn($column, $chunk)->toBase()->update(['jdy2_used_at' => now()]);
            }
        }

        return response()->json(['marked' => $n]);
    }

    /** 只列某个人自己删的；企业超管看全部走原来的接口 */
    public function recycleBin(Request $request): JsonResponse
    {
        $data = $request->validate(['enterprise_id' => 'required|integer|min:1', 'created_by' => 'required|integer|min:1', 'limit' => 'sometimes|integer|min:1|max:200']);

        return response()->json(OssFile::query()->onlyTrashed()->where('enterprise_id', $data['enterprise_id'])->where('created_by', $data['created_by'])
            ->orderByDesc('deleted_at')->limit($data['limit'] ?? 50)->get()->values());
    }
}
