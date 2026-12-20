<?php

namespace App\Http\Controllers\Api\V1;

use App\Domain\Menus\MenuAssemblyService;
use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use App\LowCode\UsersEngine\UserInfoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 用户引擎网关控制器。
 * 统一用户 CRUD 接口，并按 atomic.mode 切换远程服务/本地实现。
 */
class UsersEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    private UserInfoService $users;

    private MenuAssemblyService $menuAssembly;

    /**
     * 注入用户领域服务实例。
     */
    public function __construct(UserInfoService $users, MenuAssemblyService $menuAssembly)
    {
        $this->users = $users;
        $this->menuAssembly = $menuAssembly;
    }

    /**
     * 获取菜单树，返回 routeKey/i18nKey/icon/children 结构。
     *
     * 阶段 2：平台模板 ∩ 企业启用 ∩ 身份（super_admin / admin_perm / employee）。
     */
    public function menus(Request $request)
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        return response()->json([
            'menus' => $this->menuAssembly->assembleForCompany($companyId, $userId > 0 ? $userId : null),
        ]);
    }

    /**
     * 获取用户列表，支持按邮箱查询。
     */
    public function index(Request $request)
    {
        // email / username 查询为兼容场景保留；不传时返回分页列表。
        $email = $request->query('email');
        $username = $request->query('username');
        $limit = (int) $request->query('limit', 50);

        if (config('atomic.mode') === 'remote') {
            // remote 查询参数在网关规范化，避免下游接收脏值。
            $query = ['limit' => $limit];
            if (is_string($email) && $email !== '') {
                $query['email'] = $email;
            }
            if (is_string($username) && $username !== '') {
                $query['username'] = $username;
            }

            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->get(config('atomic.users_url') . '/api/v1/users', $query);

            return response()->json($r->json(), $r->status());
        }

        if (is_string($email) && $email !== '') {
            $user = $this->users->getByEmail($email);

            if ($user === null) {
                return response()->json(['message' => "\u{7528}\u{6237}\u{4e0d}\u{5b58}\u{5728}"], 404);
            }

            return response()->json($user);
        }

        if (is_string($username) && $username !== '') {
            $user = $this->users->getByUsername($username);

            if ($user === null) {
                return response()->json(['message' => "\u{7528}\u{6237}\u{4e0d}\u{5b58}\u{5728}"], 404);
            }

            return response()->json($user);
        }

        return response()->json($this->users->list($limit)->values());
    }

    /**
     * 按 ID 查询用户详情。
     */
    public function show(int $id, Request $request)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->get(config('atomic.users_url') . '/api/v1/users/' . $id);

            return response()->json($r->json(), $r->status());
        }

        $user = $this->users->getById($id);

        if ($user === null) {
            return response()->json(['message' => "\u{7528}\u{6237}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        return response()->json($user);
    }

    /**
     * 创建用户。
     */
    public function store(Request $request)
    {
        $rules = [
            'username' => 'required|string|max:128',
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255',
            'password' => 'required|string|min:8',
            'mobile' => 'sometimes|nullable|string|max:20',
        ];
        if (config('atomic.mode') !== 'remote') {
            $rules['username'] .= '|unique:users,username';
            $rules['email'] .= '|unique:users,email';
        }
        $data = $request->validate($rules);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->post(config('atomic.users_url') . '/api/v1/users', $data);

            return response()->json($r->json(), $r->status());
        }

        $user = $this->users->create($data);

        return response()->json($user, 201);
    }

    /**
     * 更新用户。
     */
    public function update(int $id, Request $request)
    {
        $rules = [
            'username' => 'sometimes|string|max:128',
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|max:255',
            'password' => 'sometimes|string|min:8',
            'mobile' => 'sometimes|nullable|string|max:20',
        ];
        if (config('atomic.mode') !== 'remote') {
            $rules['username'] .= '|unique:users,username,' . $id;
            $rules['email'] .= '|unique:users,email,' . $id;
        }
        $data = $request->validate($rules);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->put(config('atomic.users_url') . '/api/v1/users/' . $id, $data);

            return response()->json($r->json(), $r->status());
        }

        $user = $this->users->getById($id);

        if ($user === null) {
            return response()->json(['message' => "\u{7528}\u{6237}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        $user = $this->users->update($user, $data);

        return response()->json($user);
    }

    /**
     * 删除用户。
     */
    public function destroy(int $id, Request $request)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)
                ->withHeaders($this->authorizationHeaders($request))
                ->delete(config('atomic.users_url') . '/api/v1/users/' . $id);

            return response()->json($r->json(), $r->status());
        }

        $user = $this->users->getById($id);

        if ($user === null) {
            return response()->json(['message' => "\u{7528}\u{6237}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        $this->users->delete($user);

        return response()->json(['message' => "\u{5df2}\u{5220}\u{9664}"]);
    }
}

