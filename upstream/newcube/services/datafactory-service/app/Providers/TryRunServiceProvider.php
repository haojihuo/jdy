<?php

namespace App\Providers;

use App\TryRun\PurgeController;
use App\TryRun\RequireTryRunToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** AI 换角色试用：拆试用间时清数据流的公共表。bootstrap/providers.php 里 +1 行。两把口令都在 RequireTryRunToken 里验。 */
class TryRunServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', RequireTryRunToken::class])->delete('api/v1/internal/tryrun-data/{companyId}', PurgeController::class)->where('companyId', '[1-9][0-9]{0,17}');
    }
}
