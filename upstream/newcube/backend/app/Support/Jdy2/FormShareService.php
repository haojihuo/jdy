<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * jdy2 overlay 新增文件（G5，缺口第 7 项）：表单分享链接的存取和核对（管理接口、匿名接口共用）。
 *
 * 匿名的人没有身份。链接打开 / 提交时以「创建链接的人」为准去核对，并用他的身份落库（记录的提交人 = 分享人，
 * 修改历史里来源记为「分享链接」，另在 jdy2_form_share_submissions 记一行）：
 *   - 企业要在用（status=active）；提交时套餐不能是只读（到期 / 冻结）；
 *   - 分享人仍能搭建这个应用、表单仍是已发布状态（他失去搭建权限或表单下线，链接随之失效）；
 *   - 分享人对这个栏目有「可填」权限（超管不受限）——提交时带的 X-Form-* 权限头就是他的。
 */
final class FormShareService
{
    public const TABLE = 'jdy2_form_shares';

    public const LOG_TABLE = 'jdy2_form_share_submissions';

    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function validToken(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
    }

    public static function ipHash(string $ip): string
    {
        return hash_hmac('sha256', $ip, (string) config('app.key', 'jdy2'));
    }

    public static function find(string $token): ?object
    {
        if (! self::validToken($token)) {
            return null;
        }

        return DB::table(self::TABLE)->where('token', $token)->first();
    }

    /**
     * 链接本身的状态：null = 可用；否则 [http 状态, code, 提示]。
     *
     * @return array{0: int, 1: string, 2: string}|null
     */
    public static function state(?object $share): ?array
    {
        if ($share === null) {
            return [404, 'SHARE_NOT_FOUND', '链接不存在或已被删除，请联系分享人重新生成'];
        }
        if (! (bool) $share->enabled) {
            return [410, 'SHARE_DISABLED', '这个链接已被分享人停用'];
        }
        if ($share->expires_at !== null && strtotime((string) $share->expires_at) <= time()) {
            return [410, 'SHARE_EXPIRED', '这个链接已过期，请联系分享人重新生成'];
        }
        if ($share->max_submissions !== null && (int) $share->submit_count >= (int) $share->max_submissions) {
            return [410, 'SHARE_FULL', '这个链接收集的份数已满'];
        }
        if (CompanyHold::of((int) $share->company_id) !== null) {
            return [410, 'SHARE_UNAVAILABLE', '这个链接暂时打不开，请联系分享人']; // 企业到期冻结（product/67 §8）；不对外说原因
        }

        return null;
    }

    /**
     * 以分享人身份核对表单现在还能不能通过链接填写，能就返回给匿名者的结构和允许的字段。
     *
     * @return array{ok: true, title: string, definition_id: int, public: array<string, mixed>, access_headers: array<string, string>}|array{ok: false, status: int, code: string, message: string}
     */
    public static function resolveForm(object $share, bool $forSubmit): array
    {
        $companyId = (int) $share->company_id;
        $userId = (int) $share->created_by;
        $systemId = (int) $share->system_id;
        $columnId = (int) $share->column_id;
        $fail = static fn (int $status, string $code, string $message): array => ['ok' => false, 'status' => $status, 'code' => $code, 'message' => $message];
        $unavailable = $fail(410, 'SHARE_UNAVAILABLE', '这张表单暂时不能通过链接填写，请联系分享人');

        // 企业状态
        $c = self::company($companyId, $userId)->get(self::companyBase().'/api/v1/internal/companies/'.$companyId.'/summary');
        if ($c->status() === 404) {
            return $fail(404, 'SHARE_NOT_FOUND', '链接不存在或已被删除，请联系分享人重新生成');
        }
        if (! $c->successful()) {
            return $fail(502, 'SHARE_CHECK_FAILED', '暂时无法打开，请稍后重试');
        }
        if ((string) $c->json('status') !== 'active') {
            return $unavailable;
        }
        if ($forSubmit) {
            $sub = self::company($companyId, $userId)->get(self::companyBase().'/api/v1/companies/me/subscription');
            if ($sub->successful() && ! empty($sub->json('readonly')) && empty($sub->json('is_platform'))) {
                return $fail(410, 'SHARE_UNAVAILABLE', '这家企业的套餐已到期，暂时不能提交');
            }
        }

        // 分享人仍能搭建这个应用、表单已发布
        $pub = self::company($companyId, $userId)->get(self::columnUrl($systemId, $columnId, 'publish'));
        if (! $pub->successful() || (int) $pub->json('status') !== 1) {
            return $unavailable;
        }
        // 分享人对栏目的「可填」权限（提交时的 X-Form-* 头）
        $acc = self::company($companyId, $userId)->get(self::columnUrl($systemId, $columnId, 'publish/effective-access'));
        if (! $acc->successful() || ! is_array($acc->json())) {
            return $unavailable;
        }
        $access = $acc->json();
        if (empty($access['is_super_admin']) && empty($access['can_create'])) {
            return $unavailable;
        }

        // 表单定义
        $def = Http::timeout(30)->acceptJson()->withHeaders(self::formsHeaders($share))
            ->get(rtrim((string) config('atomic.forms_url'), '/').'/api/v1/forms/designer/definitions', ['system_id' => $systemId, 'column_id' => $columnId]);
        $definition = is_array($def->json('definition')) ? $def->json('definition') : [];
        $schema = $def->json('schema');
        if (! $def->successful() || ! is_array($schema) || (int) ($definition['id'] ?? 0) <= 0
            || (int) ($definition['system_id'] ?? 0) !== $systemId || (int) ($definition['column_id'] ?? 0) !== $columnId) {
            return $unavailable;
        }
        $public = FormShareSchema::forPublic($schema);
        if ($public['blocked'] !== []) {
            return $fail(409, 'SHARE_FORM_NEEDS_LOGIN', '这张表单有需要登录才能填写的必填项（'.implode('、', array_slice($public['blocked'], 0, 5)).'），暂时不能通过链接填写，请联系分享人');
        }
        $title = trim((string) ($schema['formSchema']['title'] ?? '')) ?: (string) $share->form_title;

        return [
            'ok' => true,
            'title' => $title !== '' ? $title : '表单填写',
            'definition_id' => (int) $definition['id'],
            'public' => $public,
            'access_headers' => self::accessHeaders($access),
        ];
    }

    /** @return array<string, string> 分享人自己提交时网关会下发的权限头（同 FormsEngineController::resolvePublishAccessHeaders） */
    private static function accessHeaders(array $data): array
    {
        $ids = $data['created_by_user_ids'] ?? null;
        $createdBy = '*';
        if (array_key_exists('created_by_user_ids', $data) && $ids !== null) {
            $list = is_array($ids) ? array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0))) : [];
            $createdBy = implode(',', $list);
        }

        return [
            'X-Form-Access-Enforce' => '1',
            'X-Form-Data-Scope' => is_string($data['data_scope'] ?? null) ? $data['data_scope'] : '',
            'X-Form-Created-By-In' => $createdBy,
            'X-Form-Can-Create' => ! empty($data['can_create']) ? '1' : '0',
            'X-Form-Can-Read' => ! empty($data['can_read']) ? '1' : '0',
            'X-Form-Can-Mutate' => ! empty($data['can_mutate']) ? '1' : '0',
            'X-Form-Is-Super-Admin' => ! empty($data['is_super_admin']) ? '1' : '0',
        ];
    }

    /** @return array<string, string> */
    public static function formsHeaders(object $share): array
    {
        return [
            'X-Company-Id' => (string) (int) $share->company_id,
            'X-User-Id' => (string) (int) $share->created_by,
            'X-System-Id' => (string) (int) $share->system_id,
        ];
    }

    private static function company(int $companyId, int $userId): PendingRequest
    {
        return Http::timeout((int) config('atomic.company_timeout', 15))->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ]);
    }

    private static function companyBase(): string
    {
        return rtrim((string) config('atomic.company_url'), '/');
    }

    private static function columnUrl(int $systemId, int $columnId, string $tail): string
    {
        return self::companyBase().'/api/v1/system-apps/'.$systemId.'/columns/'.$columnId.'/'.$tail;
    }

    /**
     * 占一个份数名额（有上限时原子地加一，满了返回 false）。提交失败要 release。
     */
    public static function reserve(int $shareId): bool
    {
        return DB::table(self::TABLE)->where('id', $shareId)->where('enabled', true)
            ->where(function ($q): void {
                $q->whereNull('max_submissions')->orWhereColumn('submit_count', '<', 'max_submissions');
            })
            ->increment('submit_count') === 1;
    }

    public static function release(int $shareId): void
    {
        DB::table(self::TABLE)->where('id', $shareId)->where('submit_count', '>', 0)->decrement('submit_count');
    }

    /** @return array<string, mixed> */
    public static function present(object $share): array
    {
        $state = self::state($share);

        return [
            'id' => (int) $share->id,
            'token' => (string) $share->token,
            'system_id' => (int) $share->system_id,
            'column_id' => (int) $share->column_id,
            'form_title' => (string) $share->form_title,
            'created_by' => (int) $share->created_by,
            'expires_at' => $share->expires_at !== null ? date(DATE_ATOM, strtotime((string) $share->expires_at)) : null,
            'enabled' => (bool) $share->enabled,
            'max_submissions' => $share->max_submissions !== null ? (int) $share->max_submissions : null,
            'submit_count' => (int) $share->submit_count,
            'status' => $state === null ? 'active' : strtolower(str_replace('SHARE_', '', $state[1])),
            'created_at' => $share->created_at !== null ? date(DATE_ATOM, strtotime((string) $share->created_at)) : null,
        ];
    }
}
