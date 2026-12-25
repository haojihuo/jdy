<?php

// AI 换角色试用：拆试用间时清单据规则的公共表。由 routes/api.php 末尾 require。两把口令都在 RequireTryRunToken 里验。
use App\TryRun\PurgeController;
use App\TryRun\RequireTryRunToken;
use Illuminate\Support\Facades\Route;

Route::delete('v1/internal/docgen/tryrun-data/{companyId}', PurgeController::class)->middleware([RequireTryRunToken::class, 'throttle:60,1'])->where('companyId', '[1-9][0-9]{0,17}');
