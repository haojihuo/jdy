<?php

namespace App\Http\Controllers;

use App\Domain\Jdy2MobileHome\HomeSwitch;
use App\Domain\Menus\AdminPermService;
use App\Models\Tenant\FormPublish;
use App\Models\Tenant\IamUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件：手机端产品首页（契约 product/79）。给网关用。
 *
 * 能看哪些栏目不自己算，直接问现成的 visible-tree（同一个控制器方法），所以权限口径永远和目录树一致；
 * 这里只在上面补「发布了没有、锁没锁」，一次给全，不用一张表一张表地问。
 */
class Jdy2MobileHomeController extends Controller
{
    public function __construct(
        private readonly FormPublishController $publish,
        private readonly AdminPermService $adminPerm,
    ) {}

    public function state(Request $request): JsonResponse
    {
        $s = HomeSwitch::state((int) $request->header('X-Company-Id', 0));

        return response()->json(['systems' => (object) $s['systems']] + $s);
    }

    public function show(Request $request, int $systemAppId): JsonResponse
    {
        $companyId = (int) $request->header('X-Company-Id', 0);
        if (! HomeSwitch::on($companyId, $systemAppId)) {
            return response()->json(['enabled' => false]);
        }
        $tree = $this->publish->visibleTree($request, $systemAppId);
        if ($tree->getStatusCode() !== 200) {
            return $tree;
        }
        $superAdmin = $this->adminPerm->getPermissionLevel($companyId, (int) $request->header('X-User-Id', 0)) === IamUser::PERMISSION_SUPER_ADMIN;
        $published = FormPublish::query()
            ->where('company_id', $companyId)->where('system_app_id', $systemAppId)->where('status', FormPublish::STATUS_PUBLISHED)
            ->pluck('column_id')->mapWithKeys(static fn ($id): array => [(int) $id => true])->all();
        // 锁表查不到时宁可整个失败、手机端回到老页面，也不要把锁住的表当成能填的
        $locked = DB::table('docgen_column_locks')->where('company_id', $companyId)->where('system_app_id', $systemAppId)
            ->pluck('column_id')->mapWithKeys(static fn ($id): array => [(int) $id => true])->all();

        $columns = [];
        self::walk($tree->getData(true), [], static function (array $node, array $groups) use (&$columns, $published, $locked): void {
            $id = (int) $node['id'];
            $type = (string) ($node['node_type'] ?? '');
            $columns[] = [
                'id' => $id,
                'name' => (string) ($node['name'] ?? ''),
                'group' => implode(' / ', $groups),
                'node_type' => $type,
                'published' => isset($published[$id]),
                'locked' => isset($locked[$id]),
                // 发布授权的每一档（只新增、管自己、管部门、管全部）都能新增，见 FormPublishService::resolveEffectiveAccess
                'can_create' => in_array($type, ['form', 'flow_form'], true) && isset($published[$id]) && ! isset($locked[$id]),
            ];
        });

        return response()->json(['enabled' => true, 'is_super_admin' => $superAdmin, 'columns' => $columns]);
    }

    /** 按菜单顺序走一遍，分组只当名字带着 */
    private static function walk(array $nodes, array $groups, callable $leaf): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            if (($node['node_type'] ?? '') === 'group') {
                self::walk((array) ($node['children'] ?? []), [...$groups, (string) ($node['name'] ?? '')], $leaf);
            } else {
                $leaf($node, $groups);
                self::walk((array) ($node['children'] ?? []), $groups, $leaf);
            }
        }
    }
}
