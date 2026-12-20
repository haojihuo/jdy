<?php

namespace App\Domain\PlatformSettings\Http;

use App\Domain\PlatformContent\ContentAudit;
use App\Domain\PlatformContent\ContentException;
use App\Domain\PlatformContent\Http\PlatformAdminGate;
use App\Domain\PlatformSettings\AiPlatformSettings;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 平台后台 Y4（契约 24；A4 C7）：sys-ai-quota。前缀 /api/v1/ai/platform-content/settings（网关 ai-generator/platform-content*）。
 *
 * 影响全体企业的库配置，按 A4 §2.4 C 类 L2：必须写原因（≤500）+ 二次确认（confirm=true），记审计（jdy-log-client，level 2）。
 * dry_run=true 只校验并返回改动对比，不要求确认、不写库（页面「确认修改」弹窗用它展示前后值）。
 */
class SettingsController extends Controller
{
    use PlatformAdminGate;

    public function index(Request $request): JsonResponse
    {
        return $this->guard($request, fn () => AiPlatformSettings::listing());
    }

    public function update(Request $request): JsonResponse
    {
        return $this->guard($request, function () use ($request) {
            $values = $request->input('values');
            if (! is_array($values) || array_is_list($values) && $values !== []) {
                throw new ContentException(422, 'SETTINGS_INVALID', 'values 必须是「设置项 → 新值」的对象（新值 null = 恢复 env 默认）。');
            }
            [$normalized, $diff] = AiPlatformSettings::validateChanges($values);
            if ($request->boolean('dry_run')) {
                return ['dry_run' => true, 'diff' => $diff];
            }
            $reason = trim((string) $request->input('reason', ''));
            if ($reason === '' || mb_strlen($reason) > 500) {
                throw new ContentException(422, 'REASON_REQUIRED', 'AI 额度与限流对所有企业生效，修改必须写明原因（不超过 500 字）。');
            }
            if ($request->input('confirm') !== true) {
                throw new ContentException(422, 'CONFIRM_REQUIRED', '这是影响全平台的修改（L2），请在确认弹窗里确认后再提交。');
            }
            AiPlatformSettings::save($normalized, $reason, $this->actorId($request), $this->actorName($request));
            ContentAudit::record($request, 'ai.settings.update', [
                'target_type' => 'ai_platform_settings',
                'target_id' => implode(',', array_keys($normalized)),
                'target_name' => 'AI 额度与限流',
                'reason' => mb_substr($reason, 0, 200),
                'level' => 2,
                'diff' => ['items' => array_map(static fn (array $d): array => ['key' => $d['key'], 'before' => $d['before'], 'after' => $d['after'], 'after_source' => $d['after_source']], $diff)],
            ]);

            return ['diff' => $diff] + AiPlatformSettings::listing();
        });
    }

    /** @param callable(): mixed $fn */
    private function guard(Request $request, callable $fn): JsonResponse
    {
        try {
            $this->assertPlatformAdmin($request);

            return response()->json(['data' => $fn()]);
        } catch (ContentException $e) {
            return $e->toResponse();
        }
    }
}
