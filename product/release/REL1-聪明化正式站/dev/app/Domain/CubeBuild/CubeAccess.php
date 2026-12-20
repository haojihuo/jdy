<?php

namespace App\Domain\CubeBuild;

use App\Acl\AclService;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Cache;

/**
 * 能不能用 AI 搭这个系统（契约 37 · 6.1）。和 P4 的 Jdy2DesignScopeGuard 同一个口径：
 * 有表单设计器维护权限，并且系统在可搭建范围里或者是自己建的；另外还要有 AI 工作台的编辑权限。
 * 动手前每次现查，权限收回马上生效；只有读进度（2.5 秒一次）允许用 15 秒内的结果。
 */
class CubeAccess
{
    public function __construct(private readonly SystemReader $reader) {}

    public static function enabled(): bool
    {
        return (bool) config('cube_build.enabled', false);
    }

    public static function assertEnabled(): void
    {
        if (! self::enabled()) {
            throw CubeError::disabled();
        }
    }

    /** @return array{super: bool} */
    public function assert(int $companyId, int $userId, int $app, bool $live = true): array
    {
        self::assertEnabled();

        return $this->check($companyId, $userId, $app, $live);
    }

    /**
     * 同 assert，但不看开关：绑定了系统的旧会话接口（BoundSessionGuard）开关关着也要照样拦。
     * 不是超管、又没权限时，顺手停掉这个人在这个系统上还在跑的搭建（S11-3）。
     *
     * @return array{super: bool}
     */
    public function check(int $companyId, int $userId, int $app, bool $live = true): array
    {
        try {
            return $this->checkOnce($companyId, $userId, $app, $live);
        } catch (CubeError $e) {
            if ($e->errorCode === 'CUBE_FORBIDDEN' && $userId > 0) {
                app(RunService::class)->stopForUser($companyId, $userId, $app);
            }
            throw $e;
        }
    }

    /** @return array{super: bool} */
    private function checkOnce(int $companyId, int $userId, int $app, bool $live): array
    {
        $key = "ai:cube:access:{$companyId}:{$userId}:{$app}";
        if (! $live && is_array($hit = Cache::get($key))) {
            return $hit;
        }
        Cache::forget($key);
        if ($companyId <= 0 || $userId <= 0 || $app <= 0) {
            throw CubeError::notFound();
        }
        // 先看系统在不在本企业：别的企业和不存在的编号，说法完全一样
        $system = $this->reader->system($companyId, $userId, $app);
        if ($system === null) {
            throw CubeError::notFound();
        }
        $perm = $this->reader->permission($companyId, $userId);
        if (! $perm['super']) {
            // R1：看「管理员权限配置 → AI 应用权限 → 手动+自动」（旧名单里能编辑的员工照旧算，见 AclService::resolve）
            $apps = app(AclService::class)->resolve($companyId, $userId)['apps'];
            if (($apps['cube_build'] ?? false) !== true) {
                throw CubeError::forbidden('您没有使用 AI 搭建的权限，请联系企业超级管理员。');
            }
            if (! $perm['maintain']) {
                throw CubeError::forbidden();
            }
            if ((int) ($system['created_by_user_id'] ?? 0) !== $userId && ! in_array($app, $this->reader->designableIds($companyId, $userId), true)) {
                throw CubeError::forbidden();
            }
        }
        $result = ['super' => $perm['super']];
        Cache::put($key, $result, 15);

        return $result;
    }

    /**
     * 这个系统适不适合用 AI 鼠标搭：没发布过、不是工作台生成的、不超过 40 张表单。
     *
     * @return array{forms_total: int, block: array{code: string, message: string}|null}
     */
    public function eligibility(int $companyId, int $userId, int $app): array
    {
        $forms = SystemReader::forms($this->reader->columns($companyId, $userId, $app));
        $max = (int) config('cube_build.max_forms', 40);
        $block = null;
        if (AiGenSession::query()->where('company_id', $companyId)->where('target_system_app_id', $app)->exists()) {
            $block = ['code' => 'CUBE_SYSTEM_STUDIO_MANAGED', 'message' => '这个系统是在 AI 工作台里生成的，请回到 AI 工作台继续修改。'];
        } elseif (count($forms) > $max) {
            $block = ['code' => 'CUBE_TOO_MANY_FORMS', 'message' => '这个系统的表单超过 '.$max.' 张，建议用 AI 工作台来做。'];
        } elseif ($forms !== [] && $this->reader->published($companyId, $userId, $app, array_map(static fn ($f) => (int) $f['id'], $forms)) !== []) {
            $block = ['code' => 'CUBE_SYSTEM_PUBLISHED', 'message' => '这个系统已经有表单发布出去在用了，AI 暂时只能搭还没发布的系统。'];
        }

        return ['forms_total' => count($forms), 'block' => $block];
    }

    public function assertEligible(int $companyId, int $userId, int $app): void
    {
        $block = $this->eligibility($companyId, $userId, $app)['block'];
        if ($block !== null) {
            throw new CubeError($block['code'], $block['message']);
        }
    }
}
