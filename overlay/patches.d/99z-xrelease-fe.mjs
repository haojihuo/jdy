/**
 * 99z-xrelease-fe.mjs —— 到期缓冲与数据释放（契约 product/67 §12，R-B）的前端锚点补丁。只插不改，跑几遍结果一样。
 * 新文件由 overlay 直接复制：components/data-release/**、store/modules/data-release/**、service/api/{release-me,data-release}.ts、
 * views/platform-manage/data-release/**。接口返回 active=false 或查不到时，下面几处都走原来的分支。
 */
export default function dataReleaseFrontendPatches(ctx) {
  const { vueweb, path, patch } = ctx;
  if (!vueweb) return;
  const src = (p) => path.join(vueweb, 'src', p);

  const routes = src('router/routes/index.ts');
  patch({ file: routes, marker: 'jdy2-release: route import', anchor: "import { generatedRoutes } from '../elegant/routes';", before: true, insert: "import { dataReleaseRoutePatches } from '@/views/platform-manage/data-release/data-release-routes'; // jdy2-release: route import\n" });
  patch({ file: routes, marker: 'jdy2-release: route patches', anchor: 'const moduleRoutePatches = [\n', insert: '  ...dataReleaseRoutePatches, // jdy2-release: route patches\n' });
  patch({ file: src('components/admin-menu/platform-group-menu.ts'), marker: "'platform-manage_data-release'", anchor: "  'platform-manage_contract-list': '客户合同清单。',\n", before: true, insert: "  'platform-manage_data-release': '套餐到期后多久停用、多久清除数据，以及待处理的企业清单。',\n" });

  const layout = src('layouts/base-layout/index.vue');
  patch({ file: layout, marker: 'jdy2-release: layout import', anchor: "import { setupMixMenuContext } from '../context';\n", before: true, insert: "import ReleaseBanner from '@/components/data-release/release-banner.vue'; // jdy2-release: layout import\nimport ReleaseFreezePage from '@/components/data-release/release-freeze-page.vue';\nimport { useLayoutCover } from '@/components/data-release/use-layout-cover';\n" });
  patch({ file: layout, marker: 'jdy2-release: layout state', anchor: 'const appStore = useAppStore();\n', insert: 'const { releaseStore, covered, menuReady } = useLayoutCover(); // jdy2-release: layout state —— 查不到、开关没开时 me 为 null，布局和原来一样\n' });
  // 停用页换回正常布局时，左侧菜单要等它的位置先出来再装，否则菜单是空的
  patch({ file: layout, marker: '<GlobalMenu v-if="menuReady"', anchor: '    <GlobalMenu', insert: ' v-if="menuReady"' });
  // 企业冻结时整页换成说明（费用中心、改密码除外）；根节点仍然只有一个，外层加的 class 照样落得上
  patch({ file: layout, marker: '<ReleaseFreezePage', anchor: '<template>\n  <AdminLayout\n', insert: '    v-else\n' });
  patch({ file: layout, marker: '<ReleaseFreezePage', anchor: '<template>\n', insert: '  <ReleaseFreezePage v-if="covered" />\n' });
  patch({ file: layout, marker: '<ReleaseBanner', anchor: '    <SubscriptionReadonlyBanner />\n', before: true, insert: '    <!-- jdy2-release: 到期规则生效的企业用新横幅，其余企业照旧 -->\n    <ReleaseBanner v-if="releaseStore.me" />\n' });
  patch({ file: layout, marker: '<SubscriptionReadonlyBanner v-else', anchor: '    <SubscriptionReadonlyBanner', insert: ' v-else' });

  const overview = src('views/plan-center/modules/overview-tab.vue');
  patch({ file: overview, marker: 'jdy2-release: overview import', anchor: "import { usePlanCenter } from './context';\n", insert: "import { useReleaseStore } from '@/store/modules/data-release'; // jdy2-release: overview import\n" });
  patch({ file: overview, marker: 'releaseStore.banner', anchor: "  if (statusUpper.value === 'EXPIRED') return", before: true, insert: "  const releaseStore = useReleaseStore(); // jdy2-release: 到期规则生效后不能再写「数据不会删除」\n  if (releaseStore.banner && ['EXPIRED', 'GRACE'].includes(statusUpper.value)) return { tone: releaseStore.banner.tone === 'red' ? 'bad' : 'warn', text: releaseStore.banner.text };\n" });

  patch({ file: overview, marker: 'jdy2-release: export row import', anchor: "import { useReleaseStore } from '@/store/modules/data-release'; // jdy2-release: overview import\n", insert: "import ReleaseExportRow from '@/components/data-release/release-export-row.vue'; // jdy2-release: export row import\n" });
  patch({ file: overview, marker: '<ReleaseExportRow', anchor: '  <div class="ov">\n', insert: '    <ReleaseExportRow />\n' });
  const gate = src('views/website/components/site-gate.vue');
  patch({ file: gate, marker: 'jdy2-release: site import', anchor: "import { useWebsite } from './use-website';\n", insert: "import { useReleaseStore } from '@/store/modules/data-release'; // jdy2-release: site import\n" });
  patch({ file: gate, marker: 'useReleaseStore().me', anchor: '  if (s.maintenance) return', before: true, insert: "  if (s.maintenance && useReleaseStore().me) return { type: 'warning', text: `官网显示「维护中」${s.maintenance_reason ? `（${s.maintenance_reason}）` : ''}：企业停用或欠费，恢复后自动上线。` };\n" });
}
