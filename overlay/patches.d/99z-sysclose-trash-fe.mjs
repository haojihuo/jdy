/**
 * 99z-sysclose-trash-fe.mjs —— 平台端「已删除系统留底」页（契约 product/60 §3.2，B2）的前端锚点补丁。
 * 只动 vueweb：router/routes/index.ts 加 2 行，platform-group-menu.ts 加 1 行说明；只插不改，跑几遍结果一样。
 * 新文件由 overlay 直接复制：service/api/system-trash.ts、views/platform-manage/system-trash/**。
 * 网关侧（菜单下发、分组表、权限点）在 sysclose 主体补丁里，routeKey = platform-manage_system-trash。
 */
export default function systemTrashFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;

  const routesIndex = path.join(vueweb, 'src', 'router/routes/index.ts');
  patch({
    file: routesIndex,
    marker: 'jdy2-sysclose: trash route import',
    anchor: "import { generatedRoutes } from '../elegant/routes';",
    before: true,
    insert: "import { systemTrashRoutePatches } from '@/views/platform-manage/system-trash/trash-routes'; // jdy2-sysclose: trash route import\n",
  });
  patch({
    file: routesIndex,
    marker: 'jdy2-sysclose: trash route patches',
    anchor: 'const moduleRoutePatches = [\n',
    insert: '  ...systemTrashRoutePatches, // jdy2-sysclose: trash route patches\n',
  });
  patch({
    file: path.join(vueweb, 'src', 'components/admin-menu/platform-group-menu.ts'),
    marker: "'platform-manage_system-trash'",
    anchor: "  'platform-manage_contract-list': '客户合同清单。',\n",
    before: true,
    insert: "  'platform-manage_system-trash': '客户删除的系统先留底一段时间，可以找回或延长保留。',\n",
  });
}
