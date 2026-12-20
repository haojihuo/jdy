<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElButton,
  ElDialog,
  ElDropdown,
  ElDropdownItem,
  ElDropdownMenu,
  ElEmpty,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElSkeleton,
  ElTabPane,
  ElTabs,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { downloadMarketTaskExport, fetchMyInstallations, fetchMyLicenses, operateMarketInstallation } from '@/service/api/market';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import {
  INSTALL_MODE,
  LICENSE_STATE,
  LICENSE_TYPE,
  LIMITED_STATES,
  installationStateMeta,
  licenseStateMeta,
  productTypeMeta,
} from '@/components/market/market-dict';
import { formatDate, remainingDays, toIds } from '@/components/market/market-utils';
import { useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError } from '@/components/market/use-market-error';
import TaskProgress from '../modules/task-progress.vue';
import LicenseDrawer from './modules/license-drawer.vue';
import UninstallDialog from './modules/uninstall-dialog.vue';
import BindingsDialog from './modules/bindings-dialog.vue';

/**
 * 我的应用（M1 §6.11）：已购授权 / 已装实例 / 订阅。
 *   授权：状态、到期、席位、来源；点开抽屉看详情（席位分配、续费、升档、续更新服务、子授权、事件）；?license=ID 直接打开（MG 闸门 renew_url）；
 *   实例：打开、升级、回滚、修复、角色与部门绑定、卸载（三种方式）；
 *   商品被锁（伙伴暂停 / 退出）：不能续费，到点转永久副本，页面给出说明。
 */
defineOptions({ name: 'AppMarketMyApps' });

const route = useRoute();
const router = useRouter();
const features = useMarketFeatures();

const tab = ref<'licenses' | 'installs' | 'subs'>('licenses');
const state = ref('');
const loading = ref(false);
const licenses = ref<Api.Market.License[]>([]);
const licTotal = ref(0);
const licPage = ref(1);
const installs = ref<Api.Market.Installation[]>([]);
const instLoading = ref(false);

async function loadLicenses() {
  loading.value = true;
  try {
    const p = await fetchMyLicenses({ state: state.value || undefined, page: licPage.value, per_page: 20 });
    licenses.value = p.items;
    licTotal.value = p.total;
  } catch (e) {
    handleMarketError(e, '加载失败');
  } finally {
    loading.value = false;
  }
}

async function loadInstalls() {
  instLoading.value = true;
  try {
    installs.value = (await fetchMyInstallations({ per_page: 200 })).items;
  } catch (e) {
    handleMarketError(e, '加载失败');
  } finally {
    instLoading.value = false;
  }
}

onMounted(() => {
  features.load();
  loadLicenses();
  loadInstalls();
});

const licById = computed(() => new Map(licenses.value.map((l) => [l.id, l])));
const subs = computed(() => licenses.value.filter((l) => l.type === 'SUBSCRIPTION' || l.type === 'TRIAL'));
const limitedCount = computed(() => licenses.value.filter((l) => LIMITED_STATES.includes(l.state)).length);

// —— 授权抽屉 ——
const drawerId = ref<number | null>(null);
watch(
  () => route.query.license,
  (v) => {
    drawerId.value = v ? Number(v) || null : null;
  },
  { immediate: true },
);

function openLicense(l: Api.Market.License) {
  router.replace({ query: { ...route.query, license: String(l.id) } }).catch(() => undefined);
}

function closeDrawer() {
  const q = { ...route.query };
  delete q.license;
  router.replace({ query: q }).catch(() => undefined);
}

function install(l: Api.Market.License) {
  router.push({ name: 'app-market_install' as never, query: { license: String(l.id) } });
}

function expireText(l: Api.Market.License) {
  if (!l.expires_at) return l.type === 'PERPETUAL' || l.type === 'FREE' ? '永久' : '—';
  const d = remainingDays(l.expires_at);
  return `${formatDate(l.expires_at)}${d !== null && d >= 0 && d <= 30 ? `（剩 ${d} 天）` : ''}`;
}

function licTitle(id: number) {
  return licById.value.get(id)?.product_title ?? `授权 #${id}`;
}

// —— 实例操作 ——
const taskId = ref('');
const taskTitle = ref('');
const taskOpen = ref(false);
const uninstallFor = ref<Api.Market.Installation | null>(null);
const bindingsFor = ref<Api.Market.Installation | null>(null);

function openSystem(i: Api.Market.Installation) {
  const sid = toIds(i.system_ids)[0];
  if (sid) router.push({ name: 'cube_system-manage' as never, query: { systemId: String(sid) } });
  else if (toIds(i.tool_ids).length) router.push({ name: 'ai-tools' as never }).catch(() => ElMessage.info('在「AI 小工具」里打开'));
}

function upgrade(i: Api.Market.Installation, mode?: 'rollback') {
  router.push({ name: 'app-market_upgrade' as never, query: { iid: i.installation_id, ...(mode ? { mode } : {}) } });
}

function canRollback(i: Api.Market.Installation) {
  return Boolean(i.rollback_until && new Date(String(i.rollback_until).replace(' ', 'T')).getTime() > Date.now());
}

async function repair(i: Api.Market.Installation) {
  const ok = await ElMessageBox.confirm('按当前版本把缺失或被误删的表单、字段、流程补回来；你改过的内容不会被覆盖。', '修复安装', {
    confirmButtonText: '开始修复',
  })
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  try {
    const r = await operateMarketInstallation(i.installation_id, 'repair');
    taskTitle.value = `修复「${licTitle(i.license_id)}」`;
    taskId.value = r.task_id;
    taskOpen.value = true;
  } catch (e) {
    handleMarketError(e, '修复失败');
  }
}

function onUninstallStarted(id: string, title: string) {
  taskTitle.value = title;
  taskId.value = id;
  taskOpen.value = true;
}

function onInstallMenu(cmd: string, i: Api.Market.Installation) {
  if (cmd === 'upgrade') upgrade(i);
  else if (cmd === 'rollback') upgrade(i, 'rollback');
  else if (cmd === 'repair') repair(i);
  else if (cmd === 'bindings') bindingsFor.value = i;
  else if (cmd === 'uninstall') uninstallFor.value = i;
}

async function onTaskDone(t?: Api.Market.Task) {
  loadInstalls();
  loadLicenses();
  // 卸载「导出数据后删除」：MI 结果带 export {task_id, file_name, rows, expires_at}，经 MA GET /market/tasks/{id}/export 下载（只有超管）
  const ex = (t?.result?.export ?? null) as Api.Market.AnyRec | null;
  if (!ex?.task_id) return;
  const ok = await ElMessageBox.confirm(
    `数据已导出（${ex.rows ?? 0} 行：每张表单一个 CSV + 配置快照，不含附件文件），文件保留到 ${formatDate(ex.expires_at)}。现在下载吗？`,
    '导出完成',
    { confirmButtonText: '下载', cancelButtonText: '稍后' },
  )
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  try {
    await downloadMarketTaskExport(String(ex.task_id), ex.file_name);
  } catch (e) {
    handleMarketError(e, '下载失败');
  }
}

function onLicPage(p: number) {
  licPage.value = p;
  loadLicenses();
}

const STATE_OPTIONS = Object.entries(LICENSE_STATE).map(([value, m]) => ({ value, label: m.label }));
</script>

<template>
  <div class="mk-page mkm">
    <div class="mk-head">
      <div>
        <h2>我的应用</h2>
        <p>企业在市场里买的、领的、试用的都在这里；装好的系统也可以在这里升级、修复和卸载。</p>
      </div>
      <div class="mk-head__actions">
        <ElButton type="primary" @click="router.push({ name: 'app-market_home' as never })">去市场逛逛</ElButton>
      </div>
    </div>

    <section v-if="limitedCount" class="mkm__warn">
      有 {{ limitedCount }} 个应用已到期或受限（只读 / 冻结），续费后恢复；数据不会丢。
    </section>

    <section class="mk-card">
      <ElTabs v-model="tab">
        <ElTabPane name="licenses" :label="`已购授权（${licTotal}）`">
          <div class="mk-toolbar">
            <ElSelect v-model="state" clearable placeholder="按状态筛选" class="w-160px" @change="loadLicenses">
              <ElOption v-for="o in STATE_OPTIONS" :key="o.value" :value="o.value" :label="o.label" />
            </ElSelect>
          </div>
          <ElSkeleton v-if="loading && !licenses.length" :rows="5" animated />
          <ElEmpty v-else-if="!licenses.length" description="还没有买过应用">
            <ElButton type="primary" @click="router.push({ name: 'app-market_home' as never })">去市场看看</ElButton>
          </ElEmpty>
          <ElTable v-else :data="licenses" row-key="id" size="small" @row-click="openLicense">
            <ElTableColumn label="应用" min-width="220">
              <template #default="{ row }">
                <div class="mkm__name">
                  <ElTag v-if="row.product_type" size="small" :type="productTypeMeta(row.product_type).tone" effect="light">
                    {{ productTypeMeta(row.product_type).label }}
                  </ElTag>
                  <b>{{ row.product_title ?? row.license_no }}</b>
                  <ElTag v-if="row.locked" size="small" type="danger" effect="plain">已停售</ElTag>
                </div>
                <small class="mk-muted">{{ row.license_no }}</small>
              </template>
            </ElTableColumn>
            <ElTableColumn label="类型" width="110">
              <template #default="{ row }">
                {{ LICENSE_TYPE[row.type] ?? row.type }}
                <div class="mk-muted">{{ INSTALL_MODE[row.mode]?.label ?? row.mode }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="100">
              <template #default="{ row }"><MarketStatusTag :meta="licenseStateMeta(row.state)" /></template>
            </ElTableColumn>
            <ElTableColumn label="到期" width="170">
              <template #default="{ row }">{{ expireText(row) }}</template>
            </ElTableColumn>
            <ElTableColumn label="席位" width="80" align="center">
              <template #default="{ row }">{{ row.seats ?? '不限' }}</template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="200" fixed="right">
              <template #default="{ row }">
                <div class="mk-actions" @click.stop>
                  <ElButton v-if="['ACTIVE', 'GRACE'].includes(row.state) && row.product_type !== 'SERVICE'" link type="primary" size="small" @click="install(row)">安装</ElButton>
                  <ElButton v-if="LIMITED_STATES.includes(row.state) || row.state === 'EXPIRED'" link type="warning" size="small" @click="openLicense(row)">续费</ElButton>
                  <ElButton link size="small" @click="openLicense(row)">详情</ElButton>
                </div>
              </template>
            </ElTableColumn>
          </ElTable>
          <div v-if="licTotal > 20" class="mk-pager">
            <ElPagination layout="total, prev, pager, next" :total="licTotal" :page-size="20" :current-page="licPage" @current-change="onLicPage" />
          </div>
        </ElTabPane>

        <ElTabPane name="installs" :label="`已装实例（${installs.length}）`">
          <ElSkeleton v-if="instLoading && !installs.length" :rows="5" animated />
          <ElEmpty v-else-if="!installs.length" description="还没有安装过" />
          <ElTable v-else :data="installs" row-key="installation_id" size="small">
            <ElTableColumn label="应用" min-width="200">
              <template #default="{ row }">
                <b>{{ licTitle(row.license_id) }}</b>
                <div class="mk-muted">{{ row.installation_id }}</div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="方式" width="90">
              <template #default="{ row }">
                <MarketStatusTag :meta="INSTALL_MODE[row.mode] ?? { label: row.mode, tone: 'info' }" />
              </template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="100">
              <template #default="{ row }"><MarketStatusTag :meta="installationStateMeta(row.state)" /></template>
            </ElTableColumn>
            <ElTableColumn label="安装时间" width="120">
              <template #default="{ row }">{{ formatDate(row.installed_at ?? '') }}</template>
            </ElTableColumn>
            <ElTableColumn label="回滚" width="120">
              <template #default="{ row }">
                <span v-if="canRollback(row)" class="mk-muted">{{ formatDate(row.rollback_until) }} 前可回滚</span>
                <span v-else class="mk-muted">—</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="操作" width="200" fixed="right">
              <template #default="{ row }">
                <div class="mk-actions">
                  <ElButton v-if="row.state === 'ACTIVE' || row.state === 'PARTIAL'" link type="primary" size="small" @click="openSystem(row)">打开</ElButton>
                  <ElDropdown v-if="row.state !== 'UNINSTALLED'" trigger="click" @command="(c: string) => onInstallMenu(c, row)">
                    <ElButton link size="small">管理</ElButton>
                    <template #dropdown>
                      <ElDropdownMenu>
                        <ElDropdownItem command="upgrade">检查更新 / 升级</ElDropdownItem>
                        <ElDropdownItem v-if="canRollback(row)" command="rollback">回滚到升级前</ElDropdownItem>
                        <ElDropdownItem command="repair">修复</ElDropdownItem>
                        <ElDropdownItem command="bindings">角色与部门绑定</ElDropdownItem>
                        <ElDropdownItem command="uninstall" divided>卸载</ElDropdownItem>
                      </ElDropdownMenu>
                    </template>
                  </ElDropdown>
                </div>
              </template>
            </ElTableColumn>
          </ElTable>
        </ElTabPane>

        <ElTabPane name="subs" :label="`订阅（${subs.length}）`">
          <ElEmpty v-if="!subs.length" description="没有订阅类的应用" />
          <div v-else class="mkm__subs">
            <div v-for="l in subs" :key="l.id" class="mkm__sub" @click="openLicense(l)">
              <div>
                <b>{{ l.product_title }}</b>
                <MarketStatusTag :meta="licenseStateMeta(l.state)" />
                <ElTag v-if="l.type === 'TRIAL'" size="small" type="warning" effect="plain">试用</ElTag>
              </div>
              <p class="mk-muted">
                {{ expireText(l) }} 到期 · {{ l.seats ? `${l.seats} 个席位` : '不限人数' }} · {{ l.auto_renew ? '已开自动续费' : '手动续费' }}
              </p>
            </div>
          </div>
        </ElTabPane>
      </ElTabs>
    </section>

    <LicenseDrawer :license-id="drawerId" @close="closeDrawer" @changed="loadLicenses" />
    <UninstallDialog :installation="uninstallFor" :title="uninstallFor ? licTitle(uninstallFor.license_id) : ''" @close="uninstallFor = null" @started="onUninstallStarted" />
    <BindingsDialog :installation="bindingsFor" :license="bindingsFor ? licById.get(bindingsFor.license_id) ?? null : null" @close="bindingsFor = null" />

    <ElDialog v-model="taskOpen" :title="taskTitle" width="560px" append-to-body destroy-on-close>
      <TaskProgress v-if="taskId" :task-id="taskId" :title="taskTitle" @done="onTaskDone" />
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkm {
  &__warn {
    padding: 10px 16px;
    border-radius: 10px;
    font-size: 13px;
    color: var(--el-color-warning-dark-2);
    background: var(--el-color-warning-light-9);
    border: 1px solid var(--el-color-warning-light-7);
  }

  &__name {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }

  &__subs {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
    gap: 12px;
  }

  &__sub {
    padding: 14px 16px;
    border-radius: 10px;
    border: 1px solid var(--el-border-color-lighter);
    cursor: pointer;

    div {
      display: flex;
      align-items: center;
      gap: 6px;
    }

    p {
      margin: 6px 0 0;
    }

    &:hover {
      border-color: var(--el-color-primary-light-5);
    }
  }
}
</style>
