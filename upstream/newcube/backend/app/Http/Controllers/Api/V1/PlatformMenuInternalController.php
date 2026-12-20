<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PlatformMenuTemplate;
use Illuminate\Http\JsonResponse;

/**
 * 平台菜单模板内部只读接口（供 company-service provision / sync 拉取）。
 */
class PlatformMenuInternalController extends Controller
{
    /**
     * GET /api/v1/internal/platform-menu-templates
     */
    public function index(): JsonResponse
    {
        $items = PlatformMenuTemplate::query()
            ->where('status', 1)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get([
                'id',
                'parent_id',
                'route_key',
                'title',
                'i18n_key',
                'icon',
                'sort_order',
                'menu_type',
                'perm_key',
                'domain',
                'visibility_rule',
                'ui_placement',
                'assignable_to_employee',
                'audience',
                'status',
            ]);

        return response()->json([
            'items' => $items,
        ]);
    }
}
