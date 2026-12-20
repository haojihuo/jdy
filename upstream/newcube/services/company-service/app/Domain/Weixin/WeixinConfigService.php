<?php

namespace App\Domain\Weixin;

use App\Models\Company;
use App\Models\CompanyWeixinConfig;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Enterprise WeChat Official Account config (control DB: company_weixin_config).
 *
 * S1 transition: dual-write companies.wechat_* so users-service can still read
 * GET /companies/{id}. After S2 switches to the internal credentials API,
 * stop dual-write and drop legacy columns.
 */
class WeixinConfigService
{
    /**
     * @return array{
     *   company_id: int,
     *   company_name: string|null,
     *   callback_url: string,
     *   appid: string|null,
     *   appsecret: string|null,
     *   token: string|null,
     *   msg_template_id: string|null,
     *   enable_visitor: bool,
     *   enable_cube: bool,
     *   address: string|null,
     *   lng: float|null,
     *   lat: float|null,
     *   updated_at: string|null
     * }
     *
     * @throws ValidationException
     */
    public function getForCompany(int $companyId): array
    {
        $company = $this->requireCompany($companyId);
        $config = CompanyWeixinConfig::query()->where('company_id', $companyId)->first();

        return $this->toPublicPayload($company, $config);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *   company_id: int,
     *   company_name: string|null,
     *   callback_url: string,
     *   appid: string|null,
     *   appsecret: string|null,
     *   token: string|null,
     *   msg_template_id: string|null,
     *   enable_visitor: bool,
     *   enable_cube: bool,
     *   address: string|null,
     *   lng: float|null,
     *   lat: float|null,
     *   updated_at: string|null
     * }
     *
     * @throws ValidationException
     */
    public function updateForCompany(int $companyId, array $input): array
    {
        $input = \App\Jdy2Weixin\SecretInput::apply($companyId, $input, $this->credentialsForCompany($companyId)); // jdy2-wxbind: blank keeps secret
        $company = $this->requireCompany($companyId);

        return DB::transaction(function () use ($company, $companyId, $input) {
            /** @var CompanyWeixinConfig $config */
            $config = CompanyWeixinConfig::query()->firstOrNew(['company_id' => $companyId]);

            $fields = [
                'appid',
                'appsecret',
                'token',
                'msg_template_id',
                'enable_visitor',
                'enable_cube',
                'address',
                'lng',
                'lat',
            ];

            foreach ($fields as $field) {
                if (! array_key_exists($field, $input)) {
                    continue;
                }

                $value = $input[$field];
                if (in_array($field, ['appid', 'appsecret', 'token', 'msg_template_id', 'address'], true)) {
                    if ($value === null) {
                        $config->{$field} = null;
                    } else {
                        $trimmed = trim((string) $value);
                        $config->{$field} = $trimmed === '' ? null : $trimmed;
                    }
                } elseif (in_array($field, ['enable_visitor', 'enable_cube'], true)) {
                    $config->{$field} = (bool) $value;
                } elseif (in_array($field, ['lng', 'lat'], true)) {
                    $config->{$field} = $value === null || $value === '' ? null : (float) $value;
                }
            }

            if (! $config->exists) {
                $config->company_id = $companyId;
                $config->enable_visitor = (bool) ($config->enable_visitor ?? false);
                $config->enable_cube = (bool) ($config->enable_cube ?? false);
            }

            $config->save();

            $this->syncLegacyCompanyColumns($company, $config);

            return $this->toPublicPayload($company->refresh(), $config->refresh());
        });
    }

    /**
     * Internal credentials for users-service H5 oa / WeChat API calls.
     *
     * @return array{
     *   company_id: int,
     *   appid: string|null,
     *   appsecret: string|null,
     *   token: string|null,
     *   msg_template_id: string|null
     * }|null  null when company does not exist
     */
    public function credentialsForCompany(int $companyId): ?array
    {
        $company = Company::query()->find($companyId);
        if ($company === null) {
            return null;
        }

        $config = CompanyWeixinConfig::query()->where('company_id', $companyId)->first();

        // Transition: fall back to companies.wechat_* when new table has no row.
        if ($config === null) {
            return [
                'company_id' => $companyId,
                'appid' => $this->nullableString($company->wechat_appid ?? null),
                'appsecret' => $this->nullableString($company->wechat_appsecret ?? null),
                'token' => $this->nullableString($company->wechat_token ?? null),
                'msg_template_id' => null,
            ];
        }

        return [
            'company_id' => $companyId,
            'appid' => $this->nullableString($config->appid),
            'appsecret' => $this->nullableString($config->appsecret),
            'token' => $this->nullableString($config->token),
            'msg_template_id' => $this->nullableString($config->msg_template_id),
        ];
    }

    public function buildCallbackUrl(int $companyId): string
    {
        $base = rtrim((string) config('weixin.callback_base_url', ''), '/');
        if ($base === '') {
            $base = rtrim((string) config('app.url', 'http://127.0.0.1'), '/');
        }

        return $base.'/api/v1/weixin/callback?cid='.$companyId;
    }

    /**
     * Sync companies.wechat_* writes into company_weixin_config (CompaniesController path).
     *
     * @param  array{wechat_appid?: mixed, wechat_appsecret?: mixed, wechat_token?: mixed}  $legacy
     */
    public function syncFromLegacyCompanyFields(int $companyId, array $legacy): void
    {
        if ($companyId <= 0) {
            return;
        }

        $hasAny = array_key_exists('wechat_appid', $legacy)
            || array_key_exists('wechat_appsecret', $legacy)
            || array_key_exists('wechat_token', $legacy);

        if (! $hasAny) {
            return;
        }

        /** @var CompanyWeixinConfig $config */
        $config = CompanyWeixinConfig::query()->firstOrNew(['company_id' => $companyId]);
        if (! $config->exists) {
            $config->company_id = $companyId;
            $config->enable_visitor = false;
            $config->enable_cube = false;
        }

        if (array_key_exists('wechat_appid', $legacy)) {
            $config->appid = $this->nullableString($legacy['wechat_appid']);
        }
        if (array_key_exists('wechat_appsecret', $legacy)) {
            $config->appsecret = $this->nullableString($legacy['wechat_appsecret']);
        }
        if (array_key_exists('wechat_token', $legacy)) {
            $config->token = $this->nullableString($legacy['wechat_token']);
        }

        $config->save();
    }

    /**
     * @throws ValidationException
     */
    private function requireCompany(int $companyId): Company
    {
        if ($companyId <= 0) {
            // Message: company ID invalid (Unicode escapes keep source ASCII-safe).
            throw ValidationException::withMessages([
                'company_id' => ["\u{4f01}\u{4e1a} ID \u{65e0}\u{6548}\u{3002}"],
            ]);
        }

        $company = Company::query()->find($companyId);
        if ($company === null) {
            // Message: company not found.
            throw ValidationException::withMessages([
                'company_id' => ["\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}\u{3002}"],
            ]);
        }

        return $company;
    }

    private function syncLegacyCompanyColumns(Company $company, CompanyWeixinConfig $config): void
    {
        $company->forceFill([
            'wechat_appid' => $config->appid,
            'wechat_appsecret' => $config->appsecret,
            'wechat_token' => $config->token,
        ])->save();
    }

    /**
     * @return array{
     *   company_id: int,
     *   company_name: string|null,
     *   callback_url: string,
     *   appid: string|null,
     *   appsecret: string|null,
     *   token: string|null,
     *   msg_template_id: string|null,
     *   enable_visitor: bool,
     *   enable_cube: bool,
     *   address: string|null,
     *   lng: float|null,
     *   lat: float|null,
     *   updated_at: string|null
     * }
     */
    private function toPublicPayload(Company $company, ?CompanyWeixinConfig $config): array
    {
        $companyId = (int) $company->id;

        return [
            'company_id' => $companyId,
            'company_name' => is_string($company->name) ? $company->name : null,
            'callback_url' => $this->buildCallbackUrl($companyId),
            'appid' => $config ? $this->nullableString($config->appid) : $this->nullableString($company->wechat_appid ?? null),
            'appsecret_set' => $this->nullableString($config ? $config->appsecret : ($company->wechat_appsecret ?? null)) !== null, // jdy2-wxbind: secret hidden
            'token' => $config ? $this->nullableString($config->token) : $this->nullableString($company->wechat_token ?? null),
            'msg_template_id' => $config ? $this->nullableString($config->msg_template_id) : null,
            'enable_visitor' => (bool) ($config?->enable_visitor ?? false),
            'enable_cube' => (bool) ($config?->enable_cube ?? false),
            'address' => $config ? $this->nullableString($config->address) : null,
            'lng' => $config?->lng !== null ? (float) $config->lng : null,
            'lat' => $config?->lat !== null ? (float) $config->lat : null,
            'updated_at' => $config?->updated_at?->toIso8601String(),
        ];
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
