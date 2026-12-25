<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Api\V1\OssEngineController;
use App\Support\Jdy2\GatewayIdentity;
use App\Support\Jdy2\Jdy2FileAccess;
use App\Support\Jdy2\Jdy2FileLink;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * 同企业内谁能动哪个文件（S06-1 / S06-4，overlay 新增文件，由 Jdy2FileAccessServiceProvider 挂到 api 组，排在 Jdy2OssGuard 之后）。
 * Jdy2OssGuard 只判「是不是本企业的文件」，这里接着判到人：
 *
 *   1. 按编号看（详情、原文件、临时地址、缩略图，以及合作伙伴的 partner/files/{id}）：见 Jdy2FileAccess::reason，开关 jdy2_files.access；
 *   2. 删除、恢复、彻底删除、回收站：只给上传人本人和企业超管；已经被单据引用的不能删（没有开关）；
 *   3. 审批签名：提交的签名文件必须存在、属于本企业、是签名图、由本人上传、没被删（没有开关）；
 *   4. 保存业务数据：里面的文件编号必须是本人看得到的（跟 access 开关；只拦能换到权限的，见 references），附件地址必须是本人见过的（jdy2_files.refs）；
 *      通过之后先把这些文件记成「已引用」再往下传——宁可多记，不能让引用着的文件被删掉。
 */
class Jdy2FileGuard
{
    /** 企业名片、合同范本这类材料本来就展示给外部企业，本企业的人当然能看 */
    private const COMPANY_VISIBLE = ['partner-profile', 'partner-template'];

    /** 这些接口的服务端会拿编号去取文件内容（识别执照、导入数据、AI 读附件） */
    private const SERVER_READS = '#^(company-cert|data-factory|ai-generator|ai-insight|ai-tools|ai-guide)(/|$)#';

    public function handle(Request $request, Closure $next): Response
    {
        if (config('atomic.mode') !== 'remote') {
            return $next($request);
        }
        $path = GatewayIdentity::apiPath($request);
        $companyId = GatewayIdentity::companyId($request);
        $userId = GatewayIdentity::userId($request);
        if ($path === null || $companyId <= 0 || $userId <= 0) {
            return $next($request);
        }

        $action = (string) ($request->route()?->getActionName() ?? '');
        $prefix = OssEngineController::class.'@';
        if (str_starts_with($action, $prefix)) {
            return $this->oss($request, $next, substr($action, strlen($prefix)), $companyId, $userId);
        }
        if (in_array($request->getRealMethod(), ['GET', 'HEAD'], true) && preg_match('#^partner/files/(\d{1,18})$#', $path, $m) === 1) {
            return $this->read($request, (int) $m[1], $companyId, $userId, 'partner') ?? $next($request);
        }
        if (! in_array($request->getRealMethod(), ['POST', 'PUT', 'PATCH'], true)) {
            return $next($request);
        }
        if (preg_match('#^approval-runtime/tasks/\d+/actions$#', $path) === 1
            && ($denied = $this->signature($request, $companyId, $userId)) !== null) {
            return $denied;
        }

        return $this->references($request, $path, $companyId, $userId) ?? $next($request);
    }

    private function oss(Request $request, Closure $next, string $method, int $companyId, int $userId): Response
    {
        if ($method === 'recycleBin') {
            return GatewayIdentity::isSuperAdmin($companyId, $userId) ? $next($request) : $this->ownRecycleBin($request, $companyId, $userId);
        }
        $reads = ['show', 'raw', 'temporaryUrl', 'thumbnails'];
        $writes = ['destroy', 'restore', 'purge'];
        if ((! in_array($method, $reads, true) && ! in_array($method, $writes, true))
            || $request->attributes->get('jdy2_oss_platform_cert_read') === true) {
            return $next($request);
        }
        $id = (int) $request->route('id');
        if (in_array($method, $writes, true)) {
            return $this->change($id, $method, $companyId, $userId) ?? $next($request);
        }

        $meta = null;
        $denied = $this->read($request, $id, $companyId, $userId, $method, $meta);
        if ($denied !== null || ! is_array($meta) || ! is_string($meta['object_key']) || ! (bool) config('jdy2_files.sign', false) || Jdy2FileLink::key() === '' || $meta['enterprise_id'] !== $companyId) {
            return $denied ?? $next($request);
        }
        if ($method === 'temporaryUrl') {
            $ttl = min(86400, max(60, (int) $request->input('ttl_seconds', 600)));
            $link = Jdy2FileLink::isPublic($meta['object_key']) ? '' : '?jt='.Jdy2FileLink::sign($meta['object_key'], time() + $ttl);

            return response()->json(['temporary_url' => $meta['public_base'].'/'.$meta['object_key'].$link]);
        }
        $response = $next($request);
        // 签名图上游不给地址，手机端因此显示不出来；权限已经判过，这里补一个短期地址
        if ($method === 'show' && $meta['biz_domain'] === 'approval-signature' && $response instanceof JsonResponse && $response->isSuccessful()) {
            $data = $response->getData(true);
            if (is_array($data) && empty($data['access_url'])) {
                $data['access_url'] = $meta['public_base'].'/'.$meta['object_key'];
                $response->setData($data);
            }
        }

        return $response;
    }

    /** 能看返回 null；$meta 带回归属信息 */
    private function read(Request $request, int $id, int $companyId, int $userId, string $via, ?array &$meta = null): ?Response
    {
        $mode = (string) config('jdy2_files.access', 'enforce');
        try {
            $meta = $id > 0 ? Jdy2FileAccess::meta($id) : null;
        } catch (Throwable $e) {
            Log::warning('jdy2.file_guard.lookup_failed', ['file_id' => $id, 'error' => $e->getMessage()]);

            return $mode === 'enforce' ? response()->json(['message' => '文件服务暂时不可用，请稍后重试'], 503) : null;
        }
        // 不存在、别家企业的：由 Jdy2OssGuard / 业务服务按各自规则回
        if ($meta === null || $meta['enterprise_id'] !== $companyId || $mode === 'off') {
            return null;
        }
        $reason = in_array($meta['biz_domain'], self::COMPANY_VISIBLE, true) ? 'company' : Jdy2FileAccess::reason($request, $meta);
        if ($reason !== null) {
            return null;
        }
        Log::warning('jdy2.file_guard.read_denied', ['company_id' => $companyId, 'user_id' => $userId, 'file_id' => $id, 'biz_domain' => $meta['biz_domain'], 'via' => $via, 'mode' => $mode]);

        return $mode === 'enforce' ? response()->json(['message' => 'File not found'], 404) : null;
    }

    private function change(int $id, string $method, int $companyId, int $userId): ?Response
    {
        try {
            $meta = $id > 0 ? Jdy2FileAccess::meta($id) : null;
        } catch (Throwable) {
            return response()->json(['message' => '文件服务暂时不可用，请稍后重试'], 503);
        }
        if ($meta === null || $meta['enterprise_id'] !== $companyId) {
            return response()->json(['message' => 'File not found'], 404);
        }
        if ($meta['created_by'] !== $userId && ! GatewayIdentity::isSuperAdmin($companyId, $userId)) {
            Log::warning('jdy2.file_guard.change_denied', ['company_id' => $companyId, 'user_id' => $userId, 'file_id' => $id, 'action' => $method]);

            return response()->json(['message' => '只有上传人和企业超级管理员可以删除或恢复文件'], 403);
        }
        if ($method !== 'restore' && ($meta['used'] || Jdy2FileAccess::sensitive($meta['biz_domain']))) {
            return response()->json(['code' => 'FILE_IN_USE', 'message' => '这个文件已经用在单据里，不能删除'], 409);
        }

        return null;
    }

    private function ownRecycleBin(Request $request, int $companyId, int $userId): Response
    {
        try {
            $r = Http::timeout(15)->acceptJson()->get(rtrim((string) config('atomic.oss_url'), '/').'/api/v1/internal/jdy2/oss/recycle-bin', [
                'enterprise_id' => $companyId, 'created_by' => $userId, 'limit' => min(200, max(1, (int) $request->query('limit', 50))),
            ]);
            if ($r->successful() && is_array($r->json())) {
                return response()->json($r->json());
            }
        } catch (Throwable) {
        }

        return response()->json(['message' => '文件服务暂时不可用，请稍后重试'], 503);
    }

    private function signature(Request $request, int $companyId, int $userId): ?Response
    {
        $given = $request->input('signature_file_id');
        if ($given === null || $given === '' || $given === 0 || $given === '0') {
            return null; // 没签；节点要求必签时由审批服务拦
        }
        $id = is_numeric($given) && preg_match('/^\d{1,18}$/', (string) $given) === 1 ? (int) $given : 0;
        try {
            $meta = $id > 0 ? Jdy2FileAccess::meta($id) : null;
        } catch (Throwable) {
            return response()->json(['message' => '暂时核对不了签名，请稍后再提交'], 503);
        }
        $ok = $meta !== null && $meta['enterprise_id'] === $companyId && $meta['biz_domain'] === 'approval-signature'
            && $meta['created_by'] === $userId && ! $meta['trashed'] && str_starts_with((string) $meta['mime_type'], 'image/');
        if ($ok) {
            return null;
        }
        Log::warning('jdy2.file_guard.signature_rejected', ['company_id' => $companyId, 'user_id' => $userId, 'file_id' => $id]);
        $message = '签名无效，请重新手写签名后再提交';

        return response()->json(['message' => $message, 'errors' => ['signature_file_id' => [$message]]], 422);
    }

    private function references(Request $request, string $path, int $companyId, int $userId): ?Response
    {
        $paths = (array) $request->attributes->get(Jdy2FileLinkFilter::ATTR_REFS, []);
        $family = Jdy2FileAccess::family($path);
        $ids = $family === [] ? [] : array_slice(Jdy2FileAccess::ids($request->all()), 0, 100);
        if (preg_match('#^company-cert/licenses/(\d{1,18})/#', $path, $m) === 1) {
            $ids[] = (int) $m[1];
        }
        if ($paths === [] && $ids === []) {
            return null;
        }

        $refs = (string) config('jdy2_files.refs', 'log');
        if ($refs !== 'off') {
            $bad = [];
            foreach ($paths as $key => $token) {
                $key = (string) $key;
                if (Jdy2FileLink::isPublic($key) || Jdy2FileLink::verify($key, (string) $token) !== null || Jdy2FileAccess::seenPath($companyId, $userId, $key)) {
                    continue;
                }
                $bad[] = $key;
            }
            if ($bad !== []) {
                Log::warning('jdy2.file_guard.unknown_path', ['company_id' => $companyId, 'user_id' => $userId, 'path' => $path, 'count' => count($bad), 'first' => substr(hash('sha256', $bad[0]), 0, 16), 'mode' => $refs]);
                if ($refs === 'enforce') {
                    return response()->json(['code' => 'FILE_REF_EXPIRED', 'message' => '内容里有失效的附件，请刷新页面后重新操作'], 422);
                }
            }
        }

        foreach ($ids as $id) {
            $meta = null;
            $denied = $this->read($request, $id, $companyId, $userId, 'reference', $meta);
            // 只拦两种：存进去再读回来就能换到权限的（文件和接口是同一类业务），服务端会按编号去取内容的。
            // 其余（比如审批单里带着同事传的表单附件）已经记了日志，不拦，免得「看过」的记录一清就交不了单
            if ($denied !== null && $denied->getStatusCode() !== 503
                && preg_match(self::SERVER_READS, $path) !== 1 && ! Jdy2FileAccess::inFamily($meta['biz_domain'] ?? null, $family)) {
                continue;
            }
            if ($denied !== null) {
                return $denied->getStatusCode() === 503 ? $denied
                    : response()->json(['code' => 'FILE_NOT_VISIBLE', 'message' => '引用的文件不存在，或你没有权限使用它，请重新上传'], 422);
            }
        }

        $this->markUsed($companyId, array_map('strval', array_keys($paths)), $ids);

        return null;
    }

    /**
     * @param  list<string>  $keys
     * @param  list<int>  $ids
     */
    private function markUsed(int $companyId, array $keys, array $ids): void
    {
        $keys = array_values(array_filter($keys, static fn (string $k): bool => Jdy2FileLink::enterprise($k) === $companyId));
        if ($keys === [] && $ids === []) {
            return;
        }
        foreach ([1, 2] as $try) {
            try {
                if (Http::timeout(5)->acceptJson()->post(rtrim((string) config('atomic.oss_url'), '/').'/api/v1/internal/jdy2/oss/files/mark-used', [
                    'enterprise_id' => $companyId, 'keys' => array_slice($keys, 0, 1000), 'ids' => $ids,
                ])->successful()) {
                    return;
                }
            } catch (Throwable) {
            }
        }
        // 记不上不拦保存；删除只有本人和超管能做，风险限于他们自己删掉刚引用的文件
        Log::error('jdy2.file_guard.mark_used_failed', ['company_id' => $companyId, 'count' => count($keys) + count($ids)]);
    }
}
