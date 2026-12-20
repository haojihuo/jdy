<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use App\LowCode\UsersEngine\RoleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class RolesEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    public function __construct(private readonly RoleService $roles)
    {
    }

    public function index(Request $request)
    {
        $data = $request->validate([
            'page' => 'sometimes|integer|min:1',
            'pageSize' => 'sometimes|integer|min:1|max:100',
            'name' => 'sometimes|nullable|string|max:64',
            'code' => 'sometimes|nullable|string|max:64',
            'status' => 'sometimes|nullable|integer|in:0,1',
        ]);

        if (config('atomic.mode') === 'remote') {
            $query = [
                'page' => (int) ($data['page'] ?? 1),
                'pageSize' => (int) ($data['pageSize'] ?? 10),
            ];
            foreach (['name', 'code', 'status'] as $k) {
                if (array_key_exists($k, $data) && $data[$k] !== null && $data[$k] !== '') {
                    $query[$k] = $data[$k];
                }
            }

            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->get(config('atomic.users_url') . '/api/v1/role', $query);

            return response()->json($r->json(), $r->status());
        }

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

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:64',
            'code' => 'required|string|max:64|unique:roles,code',
            'status' => 'required|integer|in:0,1',
            'description' => 'sometimes|nullable|string|max:255',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->post(config('atomic.users_url') . '/api/v1/role', $data);

            return response()->json($r->json(), $r->status());
        }

        $role = $this->roles->create($data);

        return response()->json($role, 201);
    }

    public function update(int $id, Request $request)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:64',
            'code' => 'sometimes|string|max:64|unique:roles,code,' . $id,
            'status' => 'sometimes|integer|in:0,1',
            'description' => 'sometimes|nullable|string|max:255',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->put(config('atomic.users_url') . '/api/v1/role/' . $id, $data);

            return response()->json($r->json(), $r->status());
        }

        $role = $this->roles->getById($id);
        if ($role === null) {
            return response()->json(['message' => "\u{89d2}\u{8272}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        $role = $this->roles->update($role, $data);

        return response()->json($role);
    }

    public function destroy(int $id, Request $request)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->delete(config('atomic.users_url') . '/api/v1/role/' . $id);

            return response()->json($r->json(), $r->status());
        }

        $role = $this->roles->getById($id);
        if ($role === null) {
            return response()->json(['message' => "\u{89d2}\u{8272}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        $this->roles->delete($role);

        return response()->json(['message' => "\u{5df2}\u{5220}\u{9664}"]);
    }

    public function batchDelete(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'integer|min:1',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->post(config('atomic.users_url') . '/api/v1/role/batch-delete', $data);

            return response()->json($r->json(), $r->status());
        }

        /** @var list<int> $ids */
        $ids = $data['ids'];
        $deleted = $this->roles->batchDelete($ids);

        return response()->json([
            'message' => "\u{5df2}\u{5220}\u{9664}",
            'deleted' => $deleted,
        ]);
    }
}

