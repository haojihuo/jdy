<?php

namespace App\Http\Controllers;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use Illuminate\Http\JsonResponse;

/** 平台端最小接口（S5 的 routes/site-admin.php 挂其余）：连通检查 + 目录 */
class PlatformController extends Controller
{
    public function ping(): JsonResponse
    {
        return $this->ok(['service' => 'site-service', 'time' => now()->toIso8601String()]);
    }

    public function catalog(SectionRegistry $sections, ThemeRegistry $themes): JsonResponse
    {
        return $this->ok(['sections' => $sections->catalog(), 'themes' => $themes->catalog()]);
    }
}
