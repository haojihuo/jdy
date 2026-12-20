<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件：栏目被单据生成规则标成「只能由程序生成」时，把 effective-access 的 can_create 改成 false。
 *
 * 只认一条路径的 GET：api/v1/system-apps/{系统}/columns/{栏目}/publish/effective-access；别的请求原样放过，不查库。
 * 企业号和上游控制器取法一样（FormPublishController::resolveCompanyId：X-Company-Id 头，没有就用 company_id 查询参数），
 * 锁表按「企业 + 系统 + 栏目」查，企业之间互不影响。
 *
 * 对所有人都生效，包括企业超级管理员（上游超管分支也是 can_create=true）：锁的意思就是这张表单的单据只从规则来。
 * 只改 can_create；能看、能改、数据范围都不动，所以生成出来的单据照常审批、照常修改。
 * 多回一个 create_locked=true，前端要提示原因时用。
 *
 * 查锁表出错（表还没建、库连不上）时不改响应，只记日志：这个接口是全平台读写表单都要过的，不能因为这一处查不了就全挡住。
 */
class DocgenCreateLock
{
    private const PATH = '#^api/v1/system-apps/(\d+)/columns/(\d+)/publish/effective-access$#';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->isMethod('GET') || preg_match(self::PATH, $request->path(), $m) !== 1) {
            return $response;
        }
        if (! $response instanceof JsonResponse || $response->getStatusCode() !== 200) {
            return $response;
        }
        $data = $response->getData(true);
        if (! is_array($data) || empty($data['can_create'])) {
            return $response;
        }
        $companyId = (int) $request->header('X-Company-Id', $request->query('company_id'));
        if ($companyId <= 0) {
            return $response;
        }

        try {
            $locked = DB::table('docgen_column_locks')
                ->where('company_id', $companyId)
                ->where('system_app_id', (int) $m[1])
                ->where('column_id', (int) $m[2])
                ->exists();
        } catch (Throwable $e) {
            Log::warning('docgen.create_lock.lookup_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return $response;
        }

        if ($locked) {
            $data['can_create'] = false;
            $data['create_locked'] = true;
            $response->setData($data);
        }

        return $response;
    }
}
