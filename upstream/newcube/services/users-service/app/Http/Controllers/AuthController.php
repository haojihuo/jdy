<?php

namespace App\Http\Controllers;

use App\Domain\Auth\AuthService;
use App\Domain\Auth\AuthConstants;
use App\Models\User;
use App\Domain\Auth\CreateEnterpriseService;
use App\Domain\Auth\SmsVerificationService;
use App\Rules\CompanyNameSafeRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Newcube\Nacos\Api\ApiError;

class AuthController extends Controller
{
    private const LOGIN_MOBILE_RULE = 'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/';

    public function __construct(
        private AuthService $auth,
        private SmsVerificationService $smsVerification,
        private CreateEnterpriseService $createEnterprise,
    ) {}

    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'username' => [
                'required',
                'string',
                'max:128',
                'unique:users,username',
                'regex:/^[\x{4e00}-\x{9fa5}a-zA-Z0-9_-]{2,16}$/u',
            ],
            'mobile' => [
                'required',
                'string',
                'max:20',
                'unique:users,mobile',
                'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/',
            ],
            'code' => ['required', 'string', 'regex:/^\d{6}$/'],
            'password' => ['required', 'string', 'regex:/^\w{6,18}$/'],
        ]);

        try {
            $payload = $this->auth->register($data['username'], $data['mobile'], $data['password'], $data['code']);
        } catch (ValidationException $e) {
            return ApiError::validationResponse($e);
        }

        return response()->json($payload, 201);
    }

    public function sendSms(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => [
                'required',
                'string',
                'max:20',
                'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/',
            ],
            'scene' => 'required|string|in:register,reset_password,change_password',
        ]);

        try {
            $mobile = $data['mobile'];
            if ($data['scene'] === AuthConstants::SMS_SCENE_CHANGE_PASSWORD) {
                $user = auth('sanctum')->user();
                if (! $user instanceof User) {
                    return response()->json(['message' => 'Unauthenticated.'], 401);
                }

                $boundMobile = trim((string) ($user->mobile ?? ''));
                if ($boundMobile === '' || $boundMobile !== $mobile) {
                    ApiError::field('AUTH_MOBILE_MISMATCH', 'mobile', 'auth.mobile_mismatch');
                }

                $mobile = $boundMobile;
            }

            $payload = $this->smsVerification->send($mobile, $data['scene']);
        } catch (ValidationException $e) {
            return ApiError::validationResponse($e);
        }

        return response()->json($payload);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mobile' => [
                'required',
                'string',
                'max:20',
                'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/',
            ],
            'code' => 'required|string|regex:/^\d{6}$/',
            'password' => 'required|string|regex:/^\w{6,18}$/',
        ]);

        try {
            $this->auth->resetPassword($data['mobile'], $data['code'], $data['password']);
        } catch (ValidationException $e) {
            return ApiError::validationResponse($e);
        }

        return response()->json(['message' => __('auth.password_reset_success')]);
    }

    public function preloginSession(Request $request): JsonResponse
    {
        $data = $request->validate($this->loginCredentialRules() + $this->passwordClientRule());

        try {
            $payload = $this->auth->preloginSession(
                $data['username'],
                $data['password'],
                $this->resolvePasswordClient($request, $data['client'] ?? null),
            );
        } catch (ValidationException $e) {
            return ApiError::validationResponse($e);
        }

        return response()->json($payload);
    }

    public function companies(Request $request): JsonResponse
    {
        $data = $request->validate($this->loginCredentialRules());

        try {
            $payload = $this->auth->companiesForCredentials($data['username'], $data['password']);
        } catch (ValidationException $e) {
            return ApiError::validationResponse($e);
        }

        return response()->json($payload);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->loginCredentialRules(),
            'company_id' => 'required|integer|min:1',
            ...$this->passwordClientRule(),
        ]);

        try {
            $payload = $this->auth->login(
                $data['username'],
                $data['password'],
                (int) $data['company_id'],
                $this->resolvePasswordClient($request, $data['client'] ?? null),
            );
        } catch (ValidationException $e) {
            return ApiError::validationResponse($e);
        }

        return response()->json($payload);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()?->currentAccessToken();
        if ($token !== null) {
            $token->delete();
        }

        return response()->json(['message' => __('auth.logged_out')]);
    }

    public function memberships(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $rows = $user->userCompanies()
            ->orderBy('company_id')
            ->get(['company_id', 'member_status', 'permission_level']);

        return response()->json([
            'memberships' => $rows->map(static function ($row): array {
                return [
                    'company_id' => (int) $row->company_id,
                    'member_status' => (string) $row->member_status,
                    'permission_level' => $row->permission_level !== null ? (string) $row->permission_level : null,
                ];
            })->values(),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();
        $token = $user->currentAccessToken();
        $companyId = null;
        if ($token instanceof \App\Models\PersonalAccessToken) {
            $companyId = $token->company_id;
        }

        return response()->json($this->auth->buildMePayload($user, $companyId !== null ? (int) $companyId : null));
    }

    public function changePassword(Request $request): JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = $request->user();

        if ($request->filled('current_password')) {
            $data = $request->validate([
                'current_password' => 'required|string|max:255',
                'password' => 'required|string|regex:/^\w{6,18}$/',
            ]);

            try {
                $this->auth->changePasswordWithCurrentPassword(
                    $user,
                    (string) $data['current_password'],
                    (string) $data['password']
                );
            } catch (ValidationException $e) {
                return ApiError::validationResponse($e);
            }

            return response()->json(['message' => __('auth.password_changed')]);
        }

        $data = $request->validate([
            'mobile' => [
                'required',
                'string',
                'max:20',
                'regex:/^1((3[0-9])|(4[01456789])|(5[012356789])|(6[2567])|(7[0-8])|(8[0-9])|(9[012356789]))[0-9]{8}$/',
            ],
            'code' => 'required|string|regex:/^\d{6}$/',
            'password' => 'required|string|regex:/^\w{6,18}$/',
        ]);

        try {
            $this->auth->changePassword($user, $data['mobile'], $data['code'], $data['password']);
        } catch (ValidationException $e) {
            return ApiError::validationResponse($e);
        }

        return response()->json(['message' => __('auth.password_changed')]);
    }

    public function createEnterprise(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['bail', 'required', 'string', 'max:128', new CompanyNameSafeRule()],
            'code' => 'required|string|max:64',
            'contact' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string|max:512',
            'identity_type' => 'sometimes|nullable|string|max:32',
            'plan_id' => 'sometimes|nullable|integer|min:1',
        ], [
            'name.required' => '请输入企业名称',
            'name.max' => '企业名称最多 128 个字，请改短一点',
        ]);

        /** @var \App\Models\User $user */
        $user = $request->user();

        try {
            $payload = $this->createEnterprise->create(
                $user,
                [
                    'name' => $data['name'],
                    'code' => $data['code'],
                    'contact' => $data['contact'] ?? null,
                    'address' => $data['address'] ?? null,
                    'identity_type' => $data['identity_type'] ?? null,
                    'plan_id' => $data['plan_id'] ?? null,
                ]
            );
        } catch (ValidationException $e) {
            return ApiError::validationResponse($e);
        }

        return response()->json($payload, 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function loginCredentialRules(): array
    {
        return [
            'username' => ['required', 'string', 'max:20', self::LOGIN_MOBILE_RULE],
            'password' => 'required|string|max:255',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function passwordClientRule(): array
    {
        return [
            'client' => 'sometimes|nullable|string|in:'.implode(',', AuthConstants::passwordAuthClients()),
        ];
    }

    private function resolvePasswordClient(Request $request, mixed $client): string
    {
        if (is_string($client) && AuthConstants::isValidPasswordAuthClient($client)) {
            return $client;
        }

        return AuthConstants::guessClientFromUserAgent($request->userAgent());
    }
}
