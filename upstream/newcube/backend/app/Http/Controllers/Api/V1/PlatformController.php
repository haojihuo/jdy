<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * 平台健康检查控制器。
 * 汇总数据库、配置中心及运行模式状态，供网关层快速探活。
 */
class PlatformController extends Controller
{
    /**
     * 返回平台健康状态汇总。
     */
    public function health()
    {
        $mysql = false;
        $mongo = false;

        try {
            DB::connection('mysql')->getPdo();
            $mysql = true;
        } catch (\Throwable) {
            // 健康检查接口容错返回，不在此抛异常中断整体探活结果。
        }

        try {
            DB::connection('mongodb')->getMongoDB()->command(['ping' => 1]);
            $mongo = true;
        } catch (\Throwable) {
            // Mongo 异常时仅标记失败，交由监控系统判定告警。
        }

        $nacosUrl = config('services.nacos.url');
        $nacosReachable = false;
        if (is_string($nacosUrl) && $nacosUrl !== '') {
            try {
                $r = Http::timeout(2)->get(rtrim($nacosUrl, '/').'/nacos/v1/console/health/readiness');
                $nacosReachable = $r->successful();
            } catch (\Throwable) {
                // Nacos 不可达不影响接口响应，但会在返回体中体现状态。
            }
        }

        return response()->json([
            'app' => config('app.name'),
            'laravel' => app()->version(),
            'atomic_mode' => config('atomic.mode'),
            'services' => [
                'mysql' => $mysql,
                'mongodb' => $mongo,
                'nacos' => $nacosReachable,
            ],
            'microservices' => config('microservices'),
        ]);
    }
}
