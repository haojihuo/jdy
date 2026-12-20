<?php

namespace App\Http\Controllers;

use App\Domain\Users\UserInfoService;
use App\Domain\Users\UserPlatformMobileService;
use App\Domain\Users\UserPlatformProfileService;
use App\Domain\Users\UserPlatformProvisionService;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

class UsersController extends Controller
{
    public function __construct(
        private readonly UserInfoService $users,
        private readonly UserPlatformProfileService $platformProfiles,
        private readonly UserPlatformProvisionService $platformProvision,
        private readonly UserPlatformMobileService $platformMobile
    ) {}

    public function index(Request $request): JsonResponse
    {
        $email = $request->query('email');
        $username = $request->query('username');
        $usernameLike = $request->query('username_like');
        $limit = (int) $request->query('limit', 50);

        if (is_string($email) && $email !== '') {
            $user = $this->users->getByEmail($email);

            if ($user === null) {
                return ApiError::json('USER_NOT_FOUND', 'users.not_found', 404);
            }

            return response()->json($user);
        }

        if (is_string($usernameLike) && trim($usernameLike) !== '') {
            return response()->json([
                'user_ids' => $this->users->listIdsByUsernameLike(trim($usernameLike), $limit),
            ]);
        }

        if (is_string($username) && $username !== '') {
            $user = $this->users->getByUsername($username);

            if ($user === null) {
                return ApiError::json('USER_NOT_FOUND', 'users.not_found', 404);
            }

            return response()->json($user);
        }

        return response()->json($this->users->list($limit)->values());
    }

    public function show(int $id): JsonResponse
    {
        $user = $this->users->getById($id);

        if ($user === null) {
            return ApiError::json('USER_NOT_FOUND', 'users.not_found', 404);
        }

        return response()->json($user);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => 'required|string|max:128|unique:users,username',
            'mobile' => [
                'sometimes',
                'nullable',
                'string',
                'max:20',
                'unique:users,mobile',
                'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/',
            ],
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:8',
        ]);

        $user = $this->users->create($data);

        return response()->json($user, 201);
    }

    public function update(int $id, Request $request): JsonResponse
    {
        /** @var User|null $user */
        $user = $this->users->getById($id);

        if ($user === null) {
            return ApiError::json('USER_NOT_FOUND', 'users.not_found', 404);
        }

        $data = $request->validate([
            'username' => 'sometimes|string|max:128|unique:users,username,' . $id,
            'mobile' => [
                'sometimes',
                'nullable',
                'string',
                'max:20',
                'unique:users,mobile,' . $id,
                'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/',
            ],
            'name' => 'sometimes|string|max:255',
            'email' => 'sometimes|email|max:255|unique:users,email,' . $id,
            'password' => 'sometimes|string|min:8',
        ]);

        $user = $this->users->update($user, $data);

        return response()->json($user);
    }

    public function destroy(int $id): JsonResponse
    {
        $user = $this->users->getById($id);

        if ($user === null) {
            return ApiError::json('USER_NOT_FOUND', 'users.not_found', 404);
        }

        $this->users->delete($user);

        return response()->json(['message' => __('users.deleted')]);
    }

    public function defaultUser(): JsonResponse
    {
        return response()->json([
            'username' => '叶子',
            'source' => 'users-service',
            'timestamp' => now()->toIso8601String(),
        ]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => 'required|string|max:20',
            'company_id' => 'sometimes|integer|min:1',
        ]);

        $companyId = isset($data['company_id']) ? (int) $data['company_id'] : null;
        $profile = $this->platformProfiles->lookupByMobile((string) $data['mobile'], $companyId);

        if ($profile === null) {
            return ApiError::json('USER_NOT_FOUND', 'users.not_found', 404);
        }

        return response()->json($profile);
    }

    public function lookupByMobiles(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobiles' => 'required|array|min:1|max:300',
            'mobiles.*' => 'string|max:20',
            'company_id' => 'sometimes|integer|min:1',
        ]);

        $companyId = isset($data['company_id']) ? (int) $data['company_id'] : null;

        return response()->json([
            'items' => $this->platformProfiles->lookupByMobiles($data['mobiles'], $companyId),
        ]);
    }

    public function batch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => 'required|string',
            'company_id' => 'sometimes|integer|min:1',
        ]);

        $rawIds = array_filter(array_map('trim', explode(',', (string) $data['ids'])));
        if ($rawIds === []) {
            ApiError::field('USER_IDS_REQUIRED', 'ids', 'users.ids_required');
        }

        $userIds = array_values(array_unique(array_filter(
            array_map(static fn (string $id) => (int) $id, $rawIds),
            static fn (int $id) => $id > 0
        )));

        if ($userIds === []) {
            ApiError::field('USER_IDS_INVALID', 'ids', 'users.ids_invalid');
        }

        if (count($userIds) > 100) {
            ApiError::field('USER_IDS_LIMIT', 'ids', 'users.ids_limit');
        }

        $companyId = isset($data['company_id']) ? (int) $data['company_id'] : null;

        return response()->json([
            'items' => $this->platformProfiles->batchProfiles($userIds, $companyId),
        ]);
    }

    public function searchByMobile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'q' => 'required|string|max:20',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);

        $userIds = $this->platformProfiles->searchUserIdsByMobileKeyword(
            (int) $data['company_id'],
            (string) $data['q'],
            (int) ($data['limit'] ?? 100)
        );

        return response()->json(['user_ids' => $userIds]);
    }

    public function provisionByMobile(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => [
                'required',
                'string',
                'max:20',
                'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/',
            ],
            'company_id' => 'required|integer|min:1',
            'display_name' => 'required|string|max:64',
            'operator_user_id' => 'sometimes|integer|min:1',
        ]);

        $result = $this->platformProvision->provisionForCompany(
            (string) $data['mobile'],
            (int) $data['company_id'],
            (string) $data['display_name'],
            isset($data['operator_user_id']) ? (int) $data['operator_user_id'] : null
        );

        $created = (bool) $result['created'];
        unset($result['created']);

        return response()->json($result, $created ? 201 : 200);
    }

    public function provisionByMobiles(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => 'required|integer|min:1',
            'operator_user_id' => 'sometimes|integer|min:1',
            'items' => 'required|array|min:1|max:300',
        ]);

        $pattern = '/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/';
        $accepted = [];
        $rejected = [];
        $seen = [];
        foreach ($data['items'] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $mobile = trim((string) ($item['mobile'] ?? ''));
            $displayName = trim((string) ($item['display_name'] ?? ''));
            if ($mobile === '' || isset($seen[$mobile])) {
                continue;
            }
            $seen[$mobile] = true;
            if (preg_match($pattern, $mobile) !== 1 || $displayName === '' || mb_strlen($displayName) > 64) {
                $rejected[] = [
                    'mobile' => $mobile,
                    'ok' => false,
                    'profile' => null,
                    'message' => "\u{624B}\u{673A}\u{53F7}\u{6216}\u{59D3}\u{540D}\u{65E0}\u{6548}",
                ];

                continue;
            }
            $accepted[] = [
                'mobile' => $mobile,
                'display_name' => $displayName,
            ];
        }

        $created = $this->platformProvision->provisionMany(
            (int) $data['company_id'],
            $accepted,
            isset($data['operator_user_id']) ? (int) $data['operator_user_id'] : null
        );

        return response()->json([
            'items' => array_merge($rejected, $created),
        ]);
    }

    /**
     * 企业管理员修改成员平台手机号（服务间调用，不经 Sanctum）。
     */
    public function updateMobile(int $id, Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => [
                'required',
                'string',
                'max:20',
                'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/',
            ],
            'company_id' => 'required|integer|min:1',
            'operator_user_id' => 'sometimes|integer|min:1',
        ]);

        $result = $this->platformMobile->updateForCompanyMember(
            $id,
            (string) $data['mobile'],
            (int) $data['company_id'],
            isset($data['operator_user_id']) ? (int) $data['operator_user_id'] : null
        );

        return response()->json($result);
    }
}

