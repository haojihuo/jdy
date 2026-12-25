<?php

namespace App\Support\Jdy2;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 「这个人能不能按编号看这个文件」（S06-1）。只判同企业内的；跨企业由 Jdy2OssGuard 先按不存在处理。
 *
 * 依据是「看过」：用户从哪条业务接口看到了这个文件（地址或编号），就记一笔，按编号来取时认这一笔。
 * 那条业务接口自己已经判过数据权限、栏目权限、审批参与、隐藏字段，所以这里不重复判，也不会和它们不一致。
 *   表单附件（地址写在单据里）：按文件路径记，路径里有随机编号，没见过的人写不出来；
 *   合同、回单、签名、证照、合作伙伴和商店材料（业务接口给的是编号）：按编号记，并且只对对应业务域有效，
 *   所以在投诉里填一个合同文件的编号再读回来，也打不开那份合同。
 */
final class Jdy2FileAccess
{
    /** 记一笔的有效期（7 天）：页面开着过了周末再点签名、合同也要能打开；每看一次单据重新算 */
    private const GRANT_TTL = 604800;

    private const MAX_GRANTS = 2000;

    /** 业务接口 → 它能证明的业务域（以 - 或 _ 结尾的是前缀） */
    private const FAMILIES = [
        '#^approval-runtime/#' => ['approval-signature'],
        '#^platform/(contracts|customers/\d+/contracts)(/|$)#' => ['company-contract', 'company-contract-voucher'],
        '#^platform/customers(/|$)#' => ['company-cert', 'company-contract', 'company-contract-voucher'], // 客户资料里的执照（平台代传的归平台企业）
        '#^(billing|platform-billing|finance)(/|$)#' => ['billing-receipt'],
        '#^company-cert/#' => ['company-cert'],
        '#^partner(/|$)#' => ['partner-', 'partner_'],
        '#^market(/|$)#' => ['market-', 'market_', 'partner-'],
        '#^(ai-generator|ai-insight|ai-tools|ai-guide)(/|$)#' => ['ai-'],
        '#^data-factory(/|$)#' => ['data-factory'],
    ];

    /** 不确定归属时也不放行的业务域 */
    private const SENSITIVE = ['approval-signature', 'company-contract', 'company-contract-voucher', 'company-cert', 'billing-receipt'];

    private const ID_KEY = '/(?:^|_)(?:file|attachment)_ids?$|^fileIds?$/';

    /** 值是文件清单的键：只认清单里的项（files: 3 这种数量不算） */
    private const LIST_KEY = '/^(?:attachments|evidence|files|images|slots)$/';

    private const FILE_URL = '#^(?:https?://[^/\s]+)?/api/v1/(?:partner|oss)/files/(\d{1,18})(?:/raw)?(?:\?\S*)?$#';

    /** @return list<string> 这条接口能证明的业务域；空 = 不是业务接口 */
    public static function family(string $path): array
    {
        foreach (self::FAMILIES as $re => $domains) {
            if (preg_match($re, $path) === 1) {
                return $domains;
            }
        }

        return [];
    }

    /** @param list<string> $family */
    public static function inFamily(?string $domain, array $family): bool
    {
        foreach ($family as $f) {
            if ($domain === $f || ($domain !== null && preg_match('/[-_]$/', $f) === 1 && str_starts_with($domain, $f))) {
                return true;
            }
        }

        return false;
    }

    /**
     * 归属：不存在返回 null；查询失败抛异常（调用方决定怎么办，不能当成「不存在」）。
     *
     * @return array{id:int, enterprise_id:int, biz_domain:?string, created_by:?int, object_key:?string, mime_type:?string, trashed:bool, used:bool, public_base:string}|null
     */
    public static function meta(int $id): ?array
    {
        $r = Http::timeout(8)->acceptJson()->get(rtrim((string) config('atomic.oss_url'), '/').'/api/v1/internal/jdy2/oss/files/'.$id.'/owner');
        if (! $r->successful() || ! is_array($r->json())) {
            throw new \RuntimeException('oss owner lookup '.$r->status());
        }
        if ($r->json('found') !== true) {
            return null;
        }
        $by = $r->json('created_by');

        return [
            'id' => $id,
            'enterprise_id' => (int) $r->json('enterprise_id'),
            'biz_domain' => is_string($r->json('biz_domain')) ? $r->json('biz_domain') : null,
            'created_by' => is_numeric($by) && (int) $by > 0 ? (int) $by : null,
            'object_key' => is_string($r->json('object_key')) ? $r->json('object_key') : null,
            'mime_type' => is_string($r->json('mime_type')) ? $r->json('mime_type') : null,
            'trashed' => $r->json('trashed') === true,
            'used' => $r->json('used') !== false, // oss 侧还是旧版时没有这个键：当作已引用，不许删
            'public_base' => (string) ($r->json('public_base') ?? ''),
        ];
    }

    /**
     * 能看返回依据；不能看返回 null。
     *
     * @param  array<string, mixed>  $meta
     */
    public static function reason(Request $request, array $meta): ?string
    {
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        $domain = $meta['biz_domain'];
        if ($domain !== null && in_array($domain, (array) config('jdy2_files.public_domains', []), true)) {
            return 'public';
        }
        if ($meta['created_by'] === $userId) {
            return 'uploader';
        }
        // 委托代操作有自己的名单（Jdy2DelegationFiles），走到这里说明已经核对过
        if ($request->attributes->get('jdy2_delegate') !== null) {
            return 'delegation';
        }
        try {
            if (is_string($meta['object_key']) && Cache::get(self::pathKey($companyId, $userId, $meta['object_key'])) !== null && ! self::sensitive($domain)) {
                return 'seen';
            }
            $family = Cache::get(self::idKey($companyId, $userId, (int) $meta['id']));
            if (is_array($family) && self::inFamily($domain, $family)) {
                return 'business';
            }
        } catch (Throwable) {
            // 缓存不可用：下面超管和老文件两条还能判
        }
        if (GatewayIdentity::isSuperAdmin($companyId, $userId)) {
            return 'super_admin';
        }
        if ($meta['created_by'] === null && ! self::sensitive($domain)) {
            Log::warning('jdy2.file_access.unknown_owner', ['company_id' => $companyId, 'user_id' => $userId, 'file_id' => $meta['id'], 'biz_domain' => $domain]);

            return 'legacy';
        }

        return null;
    }

    public static function sensitive(?string $domain): bool
    {
        return in_array($domain, self::SENSITIVE, true);
    }

    /** @param array<string, true> $paths */
    public static function rememberPaths(int $companyId, int $userId, array $paths): void
    {
        $put = [];
        foreach (array_slice(array_keys($paths), 0, self::MAX_GRANTS) as $p) {
            if (Jdy2FileLink::enterprise((string) $p) === $companyId) {
                $put[self::pathKey($companyId, $userId, (string) $p)] = 1;
            }
        }
        self::put($companyId, $userId, $put);
    }

    /**
     * @param  list<int>  $ids
     * @param  list<string>  $family
     */
    public static function rememberIds(int $companyId, int $userId, array $ids, array $family): void
    {
        $put = [];
        foreach (array_slice($ids, 0, self::MAX_GRANTS) as $id) {
            $put[self::idKey($companyId, $userId, $id)] = $family;
        }
        self::put($companyId, $userId, $put);
    }

    /** @param array<string, mixed> $put */
    private static function put(int $companyId, int $userId, array $put): void
    {
        if ($companyId <= 0 || $userId <= 0 || $put === []) {
            return;
        }
        try {
            Cache::putMany($put, self::GRANT_TTL);
        } catch (Throwable $e) {
            Log::warning('jdy2.file_access.remember_failed', ['error' => $e->getMessage()]);
        }
    }

    public static function seenPath(int $companyId, int $userId, string $path): bool
    {
        try {
            return Cache::get(self::pathKey($companyId, $userId, $path)) !== null;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 业务数据里的文件编号：只认名字就是文件编号的键，以及整个值就是文件接口地址的字符串；说明文字里夹的不算。
     *
     * @return list<int>
     */
    public static function ids(mixed $data, bool $inFiles = false, int $depth = 0): array
    {
        if ($depth > 14) {
            return [];
        }
        if (is_string($data) && preg_match(self::FILE_URL, $data, $m) === 1) {
            return [(int) $m[1]];
        }
        if (! is_array($data)) {
            return $inFiles && (is_int($data) || (is_string($data) && preg_match('/^\d{1,18}$/', $data) === 1)) && (int) $data > 0 ? [(int) $data] : [];
        }
        $out = [];
        $named = isset($data['file_id']) || isset($data['oss_file_id']);
        // 入驻申请等把文件存成 {id, name, size, type}，外面的键是自定义的栏目名
        $inFiles = $inFiles || (isset($data['id'], $data['name'], $data['size']) && is_numeric($data['size']));
        foreach ($data as $k => $v) {
            $files = is_int($k) ? $inFiles
                : (preg_match(self::ID_KEY, $k) === 1 || (is_array($v) && ($inFiles || preg_match(self::LIST_KEY, $k) === 1)) || ($inFiles && $k === 'id' && ! $named));
            foreach (self::ids($v, $files, $depth + 1) as $id) {
                $out[$id] = $id;
            }
        }

        return array_values($out);
    }

    private static function pathKey(int $companyId, int $userId, string $path): string
    {
        return 'jdy2:file:p:'.$companyId.':'.$userId.':'.md5($path);
    }

    private static function idKey(int $companyId, int $userId, int $id): string
    {
        return 'jdy2:file:i:'.$companyId.':'.$userId.':'.$id;
    }
}
