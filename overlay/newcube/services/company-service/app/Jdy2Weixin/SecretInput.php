<?php

namespace App\Jdy2Weixin;

use App\Models\CompanyWeixinConfig;
use Illuminate\Validation\ValidationException;

/**
 * jdy2 overlay 新增文件（契约 product/31 第 7 节必修漏洞 2）：保存公众号配置时「密钥留空 = 不变」。
 *
 * 接口不再把密钥回给页面，页面提交时密钥框是空的；上游把空当成「清掉」，不拦就会一保存密钥就没了。
 * 由 99r 补丁挂在 WeixinConfigService::updateForCompany 的最前面，「高级设置」和绑定向导都走这里。
 */
final class SecretInput
{
    /**
     * @param  array<string, mixed>  $input  这次提交的
     * @param  array{appid: ?string, appsecret: ?string, token: ?string}|null  $now  现在生效的；企业不存在时是 null，交给后面照常报错
     * @return array<string, mixed>
     */
    public static function apply(int $companyId, array $input, ?array $now): array
    {
        if ($now === null) {
            return $input;
        }
        $appid = array_key_exists('appid', $input) ? trim((string) $input['appid']) : (string) $now['appid'];
        $secret = trim((string) ($input['appsecret'] ?? ''));

        if ($secret === '') {
            if ($appid === '') {
                $input['appsecret'] = null; // AppID 清掉了，密钥留着没有意义
            } elseif ($appid !== (string) $now['appid'] && (string) $now['appsecret'] !== '') {
                throw ValidationException::withMessages([
                    'appsecret' => ['换了「开发者ID(AppID)」，请把「开发者密码(AppSecret)」也重新填一次，再保存。'],
                ]);
            } else {
                $input['appsecret'] = $now['appsecret'];
            }
        }

        // 还只有 companies 表里的老数据时，上游建新行会把这次没提交的项写成空，再反过来把老数据也清掉。先补上
        if (! CompanyWeixinConfig::query()->where('company_id', $companyId)->exists()) {
            foreach (['appid', 'token'] as $k) {
                if (! array_key_exists($k, $input)) {
                    $input[$k] = $now[$k];
                }
            }
        }

        return $input;
    }
}
