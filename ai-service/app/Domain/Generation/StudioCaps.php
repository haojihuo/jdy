<?php

namespace App\Domain\Generation;

use App\Acl\AclService;
use App\Billing\AiBilling;
use App\Domain\Attachments\AttachmentService;
use App\Infrastructure\Llm\ModelRegistry;
use App\Infrastructure\Llm\ModelScope;
use App\Models\AiGenSession;
use App\Models\AiTool;
use App\Support\Billing\BillingDenied;

/**
 * 工作台里「这个人现在能用什么」（契约 30 · 2.3）。前端据此决定画不画入口，后端出提示词时也用同一份判断
 * （没有可用的小工具就不该提「挂小工具」）。
 *
 * 只说结论和人话原因；模型只给对外别名，不下发供应商地址、密钥名、内部端点名。
 */
class StudioCaps
{
    public function __construct(
        private readonly ModelRegistry $models,
        private readonly AttachmentService $attachments,
        private readonly AiBilling $billing,
        private readonly AclService $acl,
    ) {}

    /** @return array<string, mixed> */
    public function for(AiGenSession $session, int $userId, ?string $role): array
    {
        $companyId = (int) $session->company_id;
        $attach = $this->attachments->capabilities($companyId);
        $isAdmin = self::allows($role, 'acl');

        return [
            'models' => $this->models(),
            'prefs' => $this->prefs($session),
            // 计划模式（契约 43 · 5.6）：{value, chosen, default, applicable, reason}
            'edit_mode' => \App\Domain\Generation\Plan\EditMode::describe($session),
            'ai_tools' => $this->aiTools($companyId, $userId, $role),
            'data' => $this->data($session, $userId, $role),
            'rules' => ['can_manage' => $isAdmin],
            // 企业级的记忆要 AI 管理员；会话级的记忆有编辑权就能改，不看这个开关
            'memory' => ['can_manage' => $isAdmin],
            'attachments' => [
                'enabled' => (bool) $attach['enabled'],
                'reason' => $attach['disabled_reason'],
                'max_file_mb' => $attach['max_file_mb'],
                'max_per_message' => $attach['max_per_message'],
                'paste_max_chars' => $attach['paste_max_chars'],
                'ext' => array_values(array_merge(
                    $attach['images_allowed'] ? $attach['image_ext'] : [],
                    $attach['files_allowed'] ? $attach['doc_ext'] : [],
                )),
            ],
        ];
    }

    /**
     * AI 小工具在工作台里能不能用：平台开关、搭建权限、套餐、有没有能挂的工具，逐项核。
     *
     * 后台任务里没有请求上的角色，$role 传 null 时按 $userId 现查（ACL 关着的环境一律放行）。
     *
     * @return array{available: bool, can_create: bool, reason: ?string}
     */
    public function aiTools(int $companyId, int $userId, ?string $role = null): array
    {
        $no = static fn (string $reason, bool $canCreate = false): array => ['available' => false, 'can_create' => $canCreate, 'reason' => $reason];

        if (! (bool) config('ai_models.studio.ai_tools', true)) {
            return $no(ExtWords::of('平台还没有开放 AI 小工具。'));
        }

        $role ??= $this->role($companyId, $userId);

        if (! self::allows($role, 'write')) {
            return $no('您没有搭建系统的权限，请联系企业管理员。');
        }

        if (! $this->feature($companyId, $userId, 'f_ai_tools')) {
            return $no(ExtWords::of('当前套餐不包含 AI 小工具。'));
        }

        // 只有企业共享且已发布的能挂到表单上（与 ToolCatalog 同一口径），私有工具挂上去别人用不了
        $usable = AiTool::query()
            ->where('company_id', $companyId)
            ->where('status', AiTool::STATUS_PUBLISHED)
            ->where('visibility', AiTool::VISIBILITY_COMPANY)
            ->where('version', '>', 0)
            ->exists();

        return $usable
            ? ['available' => true, 'can_create' => true, 'reason' => null]
            : $no(ExtWords::of('企业还没有已发布的 AI 小工具。'), true);
    }

    /** @return list<array{key: string, label: string, hint: string, deep_think: bool}> */
    private function models(): array
    {
        $list = [['key' => ModelScope::AUTO, 'label' => '自动', 'hint' => '由系统挑选，忙时自动换用其它模型', 'deep_think' => true]];

        foreach ($this->models->studioModels() as $m) {
            $list[] = ['key' => $m['key'], 'label' => $m['label'], 'hint' => $m['hint'], 'deep_think' => true];
        }

        return $list;
    }

    /** @return array{model: string, deep_think: bool} */
    private function prefs(AiGenSession $session): array
    {
        $prefs = is_array($session->prefs_json) ? $session->prefs_json : [];
        $model = (string) ($prefs['model'] ?? ModelScope::AUTO);

        return [
            // 以前选过、现在下架了的，界面上显示「自动」
            'model' => isset($this->models->studioModels()[$model]) ? $model : ModelScope::AUTO,
            'deep_think' => (bool) ($prefs['deep_think'] ?? false),
        ];
    }

    /** @return array{available: bool, reason: ?string} */
    private function data(AiGenSession $session, int $userId, ?string $role): array
    {
        $reason = match (true) {
            ! self::allows($role, 'read') => '您没有查看数据的权限，请联系企业管理员。',
            (int) $session->target_system_app_id <= 0 => '系统发布以后才能查数据。',
            ! $this->feature((int) $session->company_id, $userId, 'f_ai_insight') => '当前套餐不包含 AI 问数。',
            default => null,
        };

        return ['available' => $reason === null, 'reason' => $reason];
    }

    private function feature(int $companyId, int $userId, string $feature): bool
    {
        try {
            $this->billing->client()->feature($companyId, $feature, $userId);

            return true;
        } catch (BillingDenied) {
            return false;
        }
    }

    private function role(int $companyId, int $userId): ?string
    {
        return (bool) config('atomic.acl_enabled', true) ? (string) $this->acl->resolve($companyId, $userId)['role'] : null;
    }

    /** 角色为 null 只出现在 ACL 关着的环境（AiAccessControl 没有算角色） */
    private static function allows(?string $role, string $action): bool
    {
        return $role === null ? ! (bool) config('atomic.acl_enabled', true) : AclService::allows($role, $action);
    }
}
