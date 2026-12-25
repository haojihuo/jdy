<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2MobileHomeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件：手机端产品首页（契约 product/79） */
class Jdy2MobileHomeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->get('api/v1/forms/mobile-home', [Jdy2MobileHomeController::class, 'show']);
    }
}
