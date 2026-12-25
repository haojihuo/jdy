<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2CountersController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件：「自动加减」的网关路由。中间件和表单校验规则同一组；写接口再加「套餐到期只读」。
 * 停用不加：套餐到期以后也要停得了规则。权限在控制器里判断。
 */
class Jdy2CountersServiceProvider extends ServiceProvider
{
    private const ROUTES = [
        ['get', 'active', 'active'], ['get', 'meta', 'meta'], ['get', 'rules', 'index'], ['post', 'rules', 'store'], ['put', 'rules/{id}', 'update'], ['delete', 'rules/{id}', 'destroy'],
        ['post', 'rules/{id}/trial', 'trial'], ['post', 'rules/{id}/enable', 'enable'], ['post', 'rules/{id}/disable', 'disable'], ['get', 'ledger', 'ledger'], ['get', 'reviews', 'reviews'],
        ['get', 'balances/{id}', 'balance'], ['post', 'balances/{id}/correct', 'correct'], ['post', 'reconcile', 'reconcile'],
    ];

    public function boot(): void
    {
        $base = ['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready'];
        foreach (self::ROUTES as [$method, $path, $do]) {
            $write = $method !== 'get' && ! in_array($do, ['trial', 'disable'], true);
            Route::middleware($write ? [...$base, 'subscription.write.guard'] : $base)
                ->{$method}('api/v1/forms/counters/'.$path, Jdy2CountersController::class)->where('id', '[0-9]{1,18}')->defaults('do', $do);
        }
    }
}
