<?php

namespace App\Tools\Access;

use App\Extensions\ExtName;
use App\Models\AiCompanyConsent;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Runtime\ToolException;

/**
 * 外部 AI「授权后启用」（业务方案 §7.2）。
 *
 * 每次要把数据送出去（运行 / 测试 / AI 生成定义）之前按工具定义核五项：
 *   - 用了模型 / OCR            → allow_external_ai
 *   - 入参里有图片              → allow_images
 *   - 入参里有文件              → allow_files
 *   - 定义标了 personal_data    → allow_personal_data
 *   - 本次走的服务商            → providers 为空不限制，否则必须在列表里
 * 任何一项没过 → 403 TOOL_CONSENT_REQUIRED，并告诉前端缺哪几项、谁能授权。
 *
 * 没有授权行时按 tools.consent.default_allow 处理：生产默认 false（一项都没授权），测试环境可以用环境变量放开。
 */
class ExternalAiConsent
{
    public const CODE = 'TOOL_CONSENT_REQUIRED';

    public const LABELS = [
        'allow_external_ai' => '使用外部 AI 服务',
        'allow_images' => '图片外发',
        'allow_files' => '文件外发',
        'allow_personal_data' => '个人信息处理',
        'provider' => '当前 AI 服务商',
    ];

    /** @return array<string, mixed> 规整后的授权状态（没有行也返回完整结构） */
    public function get(int $companyId): array
    {
        $row = $companyId > 0 ? AiCompanyConsent::query()->find($companyId) : null;
        $defaultAllow = (bool) config('tools.consent.default_allow', false);

        $out = ['company_id' => $companyId, 'exists' => $row !== null, 'default_allow' => $defaultAllow];
        foreach (AiCompanyConsent::FLAGS as $flag) {
            $out[$flag] = $row !== null ? (bool) $row->{$flag} : $defaultAllow;
        }
        $out['providers'] = $row !== null && is_array($row->providers) ? array_values($row->providers) : [];
        $out['terms_acknowledged'] = $row !== null ? (bool) $row->terms_acknowledged : false;
        $out['granted_by'] = $row?->granted_by;
        $out['granted_at'] = $row?->granted_at?->toDateTimeString();
        $out['updated_by'] = $row?->updated_by;
        $out['updated_at'] = $row?->updated_at?->toDateTimeString();

        return $out;
    }

    /**
     * 超管保存五项授权。首次把 allow_external_ai 打开时记授权人 / 时间；之后只更新 updated_by。
     *
     * @param  array<string, mixed>  $data
     */
    public function save(int $companyId, int $userId, array $data): array
    {
        $row = AiCompanyConsent::query()->firstOrNew(['company_id' => $companyId]);
        $wasAllowed = (bool) $row->allow_external_ai;
        foreach (AiCompanyConsent::FLAGS as $flag) {
            if (array_key_exists($flag, $data)) {
                $row->{$flag} = (bool) $data[$flag];
            }
        }
        if (array_key_exists('providers', $data)) {
            $known = array_keys((array) config('tools.consent.providers', []));
            $row->providers = array_values(array_filter(array_map('strval', (array) $data['providers']), static fn (string $p): bool => in_array($p, $known, true)));
        }
        if (array_key_exists('terms_acknowledged', $data)) {
            $row->terms_acknowledged = (bool) $data['terms_acknowledged'];
        }
        // 开了外部 AI 就必须确认过第三方服务说明
        if ($row->allow_external_ai && ! $row->terms_acknowledged) {
            throw new ToolException('开启外部 AI 前请先阅读并确认第三方服务说明', 'TOOL_CONSENT_TERMS', 422);
        }
        // 子项依赖总开关：总开关关了，其它三项一起关
        if (! $row->allow_external_ai) {
            $row->allow_images = false;
            $row->allow_files = false;
            $row->allow_personal_data = false;
        }
        if ($row->allow_external_ai && ! $wasAllowed) {
            $row->granted_by = $userId;
            $row->granted_at = now();
        }
        $row->updated_by = $userId;
        $row->save();

        return $this->get($companyId);
    }

    /**
     * 运行 / 测试前核验。
     *
     * @param  string|array<string, string>  $provider  本次要走的服务商键（deepseek / zhipu / tencent-ocr）；
     *                                                  工作流传「服务商键 → 用到它的节点名」，所有节点的并集都要在授权范围内。
     *                                                  空数组 = 整条工作流只按规则算、什么都不外发，不需要授权。
     *
     * @throws ToolException
     */
    public function assertAllowed(int $companyId, ToolDefinition $def, string|array $provider): void
    {
        if ($provider === []) {
            return;
        }
        $need = ['allow_external_ai'];
        if ($def->hasImageInput()) {
            $need[] = 'allow_images';
        }
        if ($def->hasFileInput()) {
            $need[] = 'allow_files';
        }
        if ($def->personalData) {
            $need[] = 'allow_personal_data';
        }
        $this->assertFlags($companyId, $need, $provider);
    }

    /**
     * AI 生成 / 对话修改定义前核验（只送描述文字与样例图，不涉及表单数据）。
     *
     * @throws ToolException
     */
    public function assertDraftAllowed(int $companyId, bool $withImages, string $provider): void
    {
        $this->assertFlags($companyId, $withImages ? ['allow_external_ai', 'allow_images'] : ['allow_external_ai'], $provider);
    }

    /**
     * 语音输入（录音发给语音识别服务转成文字）前核验：只要总开关；限定了服务商名单的企业还要勾上这一家。
     *
     * @throws ToolException
     */
    public function assertSpeechAllowed(int $companyId, string $provider): void
    {
        $this->assertFlags($companyId, ['allow_external_ai'], $provider);
    }

    /** 同上，只问不抛（给「能不能用」的状态接口） */
    public function speechAllowed(int $companyId, string $provider): bool
    {
        try {
            $this->assertSpeechAllowed($companyId, $provider);

            return true;
        } catch (ToolException) {
            return false;
        }
    }

    /**
     * @param  list<string>  $need
     * @param  string|array<string, string>  $provider
     */
    private function assertFlags(int $companyId, array $need, string|array $provider): void
    {
        $state = $this->get($companyId);
        $missing = [];
        foreach ($need as $flag) {
            if (! ($state[$flag] ?? false)) {
                $missing[] = $flag;
            }
        }
        // 服务商键 → 节点名（单步处理没有节点名）
        $wanted = is_array($provider) ? $provider : [trim($provider) => ''];
        unset($wanted['']);
        $blocked = $state['providers'] === [] ? [] : array_diff_key($wanted, array_flip($state['providers']));
        if ($blocked !== []) {
            $missing[] = 'provider';
        }
        if ($missing === []) {
            return;
        }
        $labels = array_map(static fn (string $m): string => self::LABELS[$m] ?? $m, $missing);
        $message = $state['exists']
            ? '企业尚未授权「'.implode('」「', $labels).'」，请联系企业超级管理员在「'.ExtName::center().' → 外部 AI 授权」中开启'
            : '企业还没有授权使用外部 AI，请联系企业超级管理员在「'.ExtName::center().' → 外部 AI 授权」中完成授权';
        // 工作流：说清楚是哪个节点要用哪家没授权的服务商
        $known = (array) config('tools.consent.providers', []);
        $nodes = [];
        foreach ($blocked as $key => $node) {
            if ($node !== '') {
                $nodes[] = "节点「{$node}」要用 ".($known[$key] ?? $key);
            }
        }
        if ($state['exists'] && $nodes !== []) {
            $message .= '（'.implode('；', $nodes).'）';
        }

        throw new ToolException($message, self::CODE, 403, false, [
            'missing' => $missing,
            'provider' => (string) (array_key_first($blocked) ?? array_key_first($wanted) ?? ''),
            'providers' => array_keys($wanted),
        ]);
    }
}
