<?php

namespace App\Http\Controllers;

use App\Domain\Roles\RoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RolesController extends Controller
{
    public function __construct(private readonly RoleService $roles)
    {
    }

    /**
     * GET /api/v1/role
     * 查询角色列表（分页 + 条件过滤）。
     */
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'pageSize' => 'sometimes|integer|min:1|max:100',
            'name' => 'sometimes|nullable|string|max:64',
            'code' => 'sometimes|nullable|string|max:64',
            'status' => 'sometimes|nullable|integer|in:0,1',
        ]);

        $page = (int) ($data['page'] ?? 1);
        $pageSize = (int) ($data['pageSize'] ?? 10);

        $paginator = $this->roles->paginate(
            [
                'name' => $data['name'] ?? null,
                'code' => $data['code'] ?? null,
                'status' => array_key_exists('status', $data) && $data['status'] !== null ? (int) $data['status'] : null,
            ],
            $page,
            $pageSize
        );

        return response()->json([
            'list' => $paginator->items(),
            'total' => $paginator->total(),
            'page' => $paginator->currentPage(),
            'pageSize' => $paginator->perPage(),
        ]);
    }

    /**
     * POST /api/v1/role
     * 新增角色。
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:64',
            'code' => 'required|string|max:64|unique:roles,code',
            'status' => 'required|integer|in:0,1',
            'description' => 'sometimes|nullable|string|max:255',
        ]);

        $role = $this->roles->create($data);

        return response()->json($role, 201);
    }

    /**
     * PUT /api/v1/role/{id}
     * 修改角色。
     */
    public function update(int $id, Request $request): JsonResponse
    {
        $role = $this->roles->getById($id);
        if ($role === null) {
            return \Newcube\Nacos\Api\ApiError::json('ROLE_NOT_FOUND', 'common.role_not_found', 404);
        }

        $data = $request->validate([
            'name' => 'sometimes|string|max:64',
            'code' => 'sometimes|string|max:64|unique:roles,code,' . $id,
            'status' => 'sometimes|integer|in:0,1',
            'description' => 'sometimes|nullable|string|max:255',
        ]);

        $role = $this->roles->update($role, $data);

        return response()->json($role);
    }

    /**
     * DELETE /api/v1/role/{id}
     * 删除角色。
     */
    public function destroy(int $id): JsonResponse
    {
        $role = $this->roles->getById($id);
        if ($role === null) {
            return \Newcube\Nacos\Api\ApiError::json('ROLE_NOT_FOUND', 'common.role_not_found', 404);
        }

        $this->roles->delete($role);

        return response()->json(['message' => "\u{5df2}\u{5220}\u{9664}"]);
    }

    /**
     * POST /api/v1/role/batch-delete
     * 批量删除角色。
     */
    public function batchDelete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|min:1',
        ]);

        /** @var list<int> $ids */
        $ids = $data['ids'];
        $deleted = $this->roles->batchDelete($ids);

        return response()->json([
            'message' => "\u{5df2}\u{5220}\u{9664}",
            'deleted' => $deleted,
        ]);
    }
}

