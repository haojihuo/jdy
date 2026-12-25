<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  ArrowLeft,
  ChatDotRound,
  Connection,
  DataBoard,
  Delete,
  Document,
  Edit,
  Histogram,
  Loading,
  Lock,
  MagicStick,
  Monitor,
  Plus,
  Printer,
  Reading,
  Search,
  Tickets,
  User,
} from '@element-plus/icons-vue';
import type { AiAclMe, AiSystemItem } from '@/service/api/ai-system';
import { fetchAiAclMe, fetchAiSystems, resolveAiSystemError } from '@/service/api/ai-system';
import { aiErrorCode, archiveStudioSession, createBlankStudioSession } from '@/service/api/ai-studio';
import { resolveAiError } from '@/service/api/ai-generator';
import { handleQuotaError } from '@/service/api/ai-quota';
import { useAuthStore } from '@/store/modules/auth';
import AccessMembersDialog from './components/access-members-dialog.vue';
import ContextSettingsDialog from './components/context-settings-dialog.vue';
import ExpertLibrary from './components/expert-library/index.vue';
import FormPermissionsDialog from './components/form-permissions-dialog.vue';
import ProductDialog from './components/product-dialog.vue';
import ReportsDrawer from './components/reports-drawer.vue';
import SystemPrototype from './components/system-prototype.vue';

/**
 * AI 系统设置。
 *
 * 这一页只管 AI 生成的系统：已发布由 AI 托管的在上，正在生成的在下。每套系统一张横版卡片：
 * 左边原型图（上传的封面或按蓝图自动画的缩略），右边名称、简介、产物数量和五个动作
 * （可见成员 / 表单权限 / 打开工作台 / AI 问数 / 产品编辑）。
 * 数据与权限全在 ai-service 里，平台的四个业务微服务（表单 / 数据工厂 / 审批 / 打印）
 * 一个字没动，网关也只是透传。
 */
defineOptions({ name: 'AiSystem' });

const router = useRouter();
const authStore = useAuthStore();

/** 列表 / 专家库，同一路由内局部切换（和 CUBE 系统设置的子视图一个做法） */
const subView = ref<'list' | 'experts'>('list');

const me = ref<AiAclMe | null>(null);
const meError = ref('');
const loading = ref(false);
const generating = ref<AiSystemItem[]>([]);
const managed = ref<AiSystemItem[]>([]);
const keyword = ref('');

const contextSettingsRef = ref<InstanceType<typeof ContextSettingsDialog> | null>(null);
const membersRef = ref<InstanceType<typeof AccessMembersDialog> | null>(null);
const permissionsRef = ref<InstanceType<typeof FormPermissionsDialog> | null>(null);
const productRef = ref<InstanceType<typeof ProductDialog> | null>(null);
const reportsRef = ref<InstanceType<typeof ReportsDrawer> | null>(null);

const can = computed(() => me.value?.can ?? null);
/** R1：AI 问数、报告管理按「AI 应用权限 → AI 问数」显示；旧服务没有 apps 时沿用 can.read */
const canInsight = computed(() => (me.value?.apps ? me.value.apps.insight !== 'none' : Boolean(can.value?.read)));
const canInsightReport = computed(() => (me.value?.apps ? me.value.apps.insight === 'edit' : Boolean(can.value?.write)));
const isSuperAdmin = computed(() => me.value?.permission_level === 'super_admin');
const forbidden = computed(() => me.value !== null && me.value.role === 'none');

function matches(item: AiSystemItem) {
  const k = keyword.value.trim().toLowerCase();
  if (!k) return true;
  return (
    item.name.toLowerCase().includes(k) ||
    (item.title ?? '').toLowerCase().includes(k) ||
    (item.product?.summary ?? '').toLowerCase().includes(k) ||
    (item.intent_text ?? '').toLowerCase().includes(k)
  );
}

const generatingFiltered = computed(() => generating.value.filter(matches));
const managedFiltered = computed(() => managed.value.filter(matches));

const roleLabel = computed(() => {
  switch (me.value?.role) {
    case 'admin':
      return me.value.inherited ? '管理员（企业超管）' : '管理员';
    case 'editor':
      return '编辑';
    case 'viewer':
      return '只读';
    default:
      return '';
  }
});

async function loadMe() {
  try {
    me.value = await fetchAiAclMe();
    meError.value = '';
  } catch (error) {
    meError.value = resolveAiSystemError(error, 'AI 服务暂时不可用');
  }
}

async function loadSystems() {
  if (forbidden.value) return;
  loading.value = true;
  try {
    const view = await fetchAiSystems();
    generating.value = view.generating;
    managed.value = view.managed;
  } catch (error) {
    ElMessage.error(resolveAiSystemError(error, '加载 AI 系统清单失败'));
  } finally {
    loading.value = false;
  }
}

async function reload() {
  await loadMe();
  await loadSystems();
}

/** 工作台开在新页签：生成一套系统要来回改十几分钟，用户多半还要回来看别的 */
function openStudio(item: AiSystemItem) {
  const href = router.resolve({ name: 'ai-studio', query: { session: String(item.session_id) } }).href;
  window.open(href, '_blank');
}

/**
 * 企业「AI 生成规则」页（契约 17 · A7）。路由由 elegant 按 views/ai-settings/rules 生成，网关按 AI 工作台权限下发；
 * 路由不存在（旧构建）时不显示按钮。名字用字符串变量，构建前的路由类型里还没有这个键。
 */
const rulesRouteName: string = 'ai-settings_rules';
const hasRulesRoute = computed(() => router.hasRoute(rulesRouteName));
function openRules() {
  router.push({ name: rulesRouteName });
}

/** AI 问数也开新页签：对话式查数会待很久，不该占着设置页 */
function openInsight(item: AiSystemItem) {
  if (!item.system_app_id) return;
  const href = router.resolve({ name: 'ai-insight', query: { system: String(item.system_app_id) } }).href;
  window.open(href, '_blank');
}

function onReports() {
  reportsRef.value?.open(
    managed.value
      .map((m) => ({ system_app_id: m.system_app_id ?? 0, name: m.name }))
      .filter((s) => s.system_app_id > 0),
  );
}

const creating = ref(false);

/**
 * 创建系统：直接建一个空白会话，在当前页签进工作台，需求在工作台里说。
 *
 * 连点两下只建一个：这里先挡一道，后端对没动过的空白会话也会返回同一个。
 * 成功后不把 creating 放开 —— 跳转还没完成的那一小会儿里按钮仍然不能再点。
 */
async function onCreate() {
  if (creating.value) return;
  creating.value = true;
  try {
    const session = await createBlankStudioSession();
    await router.push({ name: 'ai-studio', query: { session: String(session.id) } });
  } catch (error) {
    if (!handleQuotaError(error)) ElMessage.error(aiErrorCode(error) === 'AI_SERVICE_UNREACHABLE' ? 'AI 现在连不上，系统没有建成，请稍后再试。' : resolveAiError(error, '没能创建系统，请稍后再试一次'));
    creating.value = false;
  }
}

/**
 * R1：AI 相关的权限统一到「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」，这里只跳过去。
 * 那个页面只有企业超管（或有内部组织编辑权限的管理员）进得去，所以按钮只给企业超管显示。
 */
function onAcl() {
  router.push({ name: 'org-permission_admin-permission' as never, query: { tab: 'basic' } }).catch(() => {
    ElMessage.info('请到左侧栏「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」里设置');
  });
}

/** 附件与联网（AIK）：企业明确关闭 studio 的附件分析、联网调研；默认开 */
function onContextSettings() {
  contextSettingsRef.value?.open();
}

function onMembers(item: AiSystemItem) {
  membersRef.value?.open(item);
}

function onPermissions(item: AiSystemItem) {
  permissionsRef.value?.open(item);
}

function onProduct(item: AiSystemItem) {
  productRef.value?.open(item);
}

async function onDiscard(item: AiSystemItem) {
  try {
    await ElMessageBox.confirm(
      `确定丢弃「${item.name}」这个生成任务吗？还没发布，丢了就没了。`,
      '丢弃生成任务',
      { confirmButtonText: '丢弃', cancelButtonText: '取消', type: 'warning' },
    );
  } catch {
    return;
  }
  try {
    await archiveStudioSession(item.session_id);
    await loadSystems();
  } catch (error) {
    ElMessage.error(resolveAiError(error, '丢弃失败'));
  }
}

function lastRunTag(item: AiSystemItem): { type: 'success' | 'warning' | 'danger' | 'info'; text: string } | null {
  const run = item.last_run;
  if (!run) return null;
  if (run.status === 'succeeded') return { type: 'success', text: run.kind === 'sync' ? '已同步' : '已发布' };
  if (run.status === 'partially_succeeded') return { type: 'warning', text: '部分成功' };
  if (run.status === 'failed') return { type: 'danger', text: '上次失败' };
  return { type: 'info', text: '处理中' };
}

/** 卡片上的产物数量，只列有的 */
function stats(item: AiSystemItem) {
  const c = item.overview?.counts;
  if (!c) return [];
  const all = [
    { icon: Document, n: c.forms, label: '张表单' },
    { icon: DataBoard, n: c.dashboards, label: '个仪表盘' },
    { icon: Histogram, n: c.aggregate_pages, label: '张报表' },
    { icon: Connection, n: c.approval_flows, label: '条流转' },
    { icon: Printer, n: c.print_templates, label: '个打印模板' },
  ];
  return all.filter((s) => s.n > 0);
}

function description(item: AiSystemItem) {
  return item.product?.summary?.trim() || item.intent_text?.trim() || '';
}

function fmtTime(iso: string | null) {
  if (!iso) return '';
  const d = new Date(iso);
  if (Number.isNaN(d.getTime())) return '';
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

/** 切回这一页签时刷新一次：工作台在别的页签里发布完，这边的卡片得跟着变 */
function onVisible() {
  if (document.visibilityState === 'visible' && subView.value === 'list') {
    loadSystems();
  }
}

onMounted(async () => {
  if (!authStore.userInfo.userId) {
    await authStore.initUserInfo();
  }
  await reload();
  document.addEventListener('visibilitychange', onVisible);
});

onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', onVisible);
});
</script>

<template>
  <div
    class="h-full min-h-0 flex-col-stretch flex-1 gap-16px overflow-hidden lt-sm:min-h-500px lt-sm:overflow-auto"
  >
    <ElCard
      class="h-full min-h-0 flex flex-col card-wrapper sm:flex-1-hidden"
      body-class="ai-system-card-body"
    >
      <template #header>
        <div class="flex items-center justify-between gap-12px lt-sm:flex-col lt-sm:items-stretch">
          <div class="flex items-center gap-8px">
            <ElButton v-if="subView === 'experts'" text @click="subView = 'list'">
              <ElIcon class="mr-4px"><ArrowLeft /></ElIcon>
              返回
            </ElButton>
            <p class="m-0 shrink-0 whitespace-nowrap text-16px text-[var(--el-text-color-primary)] font-600">
              {{ subView === 'experts' ? '专家库编辑' : 'AI 系统设置' }}
            </p>
            <ElTag v-if="roleLabel && subView === 'list'" size="small" effect="plain" type="info">
              {{ roleLabel }}
            </ElTag>
          </div>

          <div v-if="subView === 'list' && !forbidden" class="flex flex-wrap items-center justify-end gap-12px">
            <ElInput
              v-model="keyword"
              clearable
              class="max-w-full w-280px"
              placeholder="搜索系统名称 / 简介 / 需求描述"
            >
              <template #prefix>
                <ElIcon class="text-[var(--el-text-color-placeholder)]">
                  <Search />
                </ElIcon>
              </template>
            </ElInput>

            <ElButton v-if="canInsight" class="shrink-0" @click="onReports">
              <ElIcon class="mr-4px"><Document /></ElIcon>
              报告管理
            </ElButton>

            <ElButton v-if="hasRulesRoute" class="shrink-0" @click="openRules">
              <ElIcon class="mr-4px"><Tickets /></ElIcon>
              生成规则
            </ElButton>

            <ElButton v-if="can?.experts" class="shrink-0" @click="subView = 'experts'">
              <ElIcon class="mr-4px"><Reading /></ElIcon>
              专家库编辑
            </ElButton>

            <ElButton v-if="can?.acl" class="shrink-0" @click="onContextSettings">
              <ElIcon class="mr-4px"><Connection /></ElIcon>
              附件与联网
            </ElButton>

            <ElTooltip v-if="isSuperAdmin" content="AI 权限已统一到「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」" placement="bottom">
              <ElButton class="shrink-0" @click="onAcl">
                <ElIcon class="mr-4px"><Lock /></ElIcon>
                权限设置
              </ElButton>
            </ElTooltip>

            <ElButton v-if="can?.write" type="primary" class="ai-system__create shrink-0" :loading="creating" @click="onCreate">
              <ElIcon v-if="!creating" class="mr-4px"><Plus /></ElIcon>
              创建系统
            </ElButton>
          </div>
        </div>
      </template>

      <!-- 专家库：原封不动把 AI 工作流（专家）管理页放进来 -->
      <div v-if="subView === 'experts'" class="min-h-0 flex-1 overflow-y-auto p-20px">
        <ExpertLibrary />
      </div>

      <!-- 没进名单 -->
      <ElResult
        v-else-if="forbidden"
        class="m-auto"
        icon="warning"
        title="你还没有「AI 生成系统」的权限"
        sub-title="请让企业超级管理员在「组织权限 → 管理员权限配置 → 基础设置 → AI 应用权限」里给你开通。"
      />

      <ElResult
        v-else-if="meError"
        class="m-auto"
        icon="error"
        title="AI 服务暂时不可用"
        :sub-title="meError"
      >
        <template #extra>
          <ElButton type="primary" @click="reload">重试</ElButton>
        </template>
      </ElResult>

      <div v-else class="ai-system__scroll min-h-0 flex-1 overflow-y-auto">
        <div v-loading="loading" class="ai-system__page">
          <!-- AI 托管的系统 -->
          <section class="ai-system__section">
            <header class="ai-system__section-head">
              <span class="ai-system__section-icon ai-system__section-icon--managed">
                <ElIcon :size="15"><Monitor /></ElIcon>
              </span>
              <div class="min-w-0 flex-1">
                <h2 class="ai-system__section-title">
                  AI 托管的系统
                  <span class="ai-system__count">{{ managedFiltered.length }}</span>
                </h2>
                <p class="ai-system__section-sub">已经在用的系统，要改就回工作台里说一句</p>
              </div>
            </header>

            <div v-if="managedFiltered.length" class="ai-system__list">
              <article v-for="item in managedFiltered" :key="item.session_id" class="sys-card">
                <div
                  class="sys-card__media"
                  role="button"
                  tabindex="0"
                  :title="`打开「${item.name}」工作台`"
                  @click="openStudio(item)"
                  @keydown.enter.prevent="openStudio(item)"
                >
                  <SystemPrototype :item="item" />
                </div>

                <div class="sys-card__body">
                  <header class="sys-card__head">
                    <h3 class="sys-card__title" :title="item.name">{{ item.name }}</h3>
                    <ElTag size="small" effect="light" type="primary" round>AI 托管</ElTag>
                    <ElTag v-if="lastRunTag(item)" size="small" :type="lastRunTag(item)!.type" effect="light" round>
                      {{ lastRunTag(item)!.text }}
                    </ElTag>
                  </header>

                  <p class="sys-card__desc" :title="description(item)">{{ description(item) || '暂无简介' }}</p>

                  <ul v-if="stats(item).length" class="sys-card__stats">
                    <li v-for="s in stats(item)" :key="s.label">
                      <ElIcon :size="13"><component :is="s.icon" /></ElIcon>
                      <b>{{ s.n }}</b>
                      <span>{{ s.label }}</span>
                    </li>
                  </ul>

                  <footer class="sys-card__foot">
                    <span class="sys-card__meta">
                      <template v-if="item.updated_at">更新于 {{ fmtTime(item.updated_at) }}</template>
                      <template v-if="item.system_app_id"> · 系统 ID {{ item.system_app_id }}</template>
                    </span>
                    <div class="sys-card__actions">
                      <ElButton v-if="can?.write" @click="onMembers(item)">
                        <ElIcon class="mr-4px"><User /></ElIcon>
                        可见成员
                      </ElButton>
                      <ElButton v-if="can?.write" :disabled="!item.system_app_id" @click="onPermissions(item)">
                        <ElIcon class="mr-4px"><Lock /></ElIcon>
                        表单权限
                      </ElButton>
                      <ElButton @click="openStudio(item)">
                        <ElIcon class="mr-4px"><Monitor /></ElIcon>
                        打开工作台
                      </ElButton>
                      <ElButton v-if="canInsight" type="primary" class="sys-card__insight" :disabled="!item.system_app_id" @click="openInsight(item)">
                        <ElIcon class="mr-4px"><ChatDotRound /></ElIcon>
                        AI问数
                      </ElButton>
                      <ElButton v-if="can?.write" @click="onProduct(item)">
                        <ElIcon class="mr-4px"><Edit /></ElIcon>
                        产品编辑
                      </ElButton>
                    </div>
                  </footer>
                </div>
              </article>
            </div>
            <div v-else class="ai-system__empty">
              <ElEmpty :image-size="72" description="还没有 AI 托管的系统">
                <ElButton v-if="can?.write" type="primary" class="ai-system__create" :loading="creating" @click="onCreate">
                  <ElIcon v-if="!creating" class="mr-4px"><Plus /></ElIcon>
                  创建系统
                </ElButton>
              </ElEmpty>
            </div>
          </section>

          <!-- AI 生成中 -->
          <section class="ai-system__section">
            <header class="ai-system__section-head">
              <span class="ai-system__section-icon ai-system__section-icon--draft">
                <ElIcon :size="15"><MagicStick /></ElIcon>
              </span>
              <div class="min-w-0 flex-1">
                <h2 class="ai-system__section-title">
                  AI 生成中
                  <span class="ai-system__count">{{ generatingFiltered.length }}</span>
                </h2>
                <p class="ai-system__section-sub">还没发布成系统，点开继续</p>
              </div>
            </header>

            <div v-if="generatingFiltered.length" class="ai-system__list">
              <article
                v-for="item in generatingFiltered"
                :key="item.session_id"
                class="sys-card sys-card--draft"
              >
                <div
                  class="sys-card__media"
                  role="button"
                  tabindex="0"
                  :title="`打开「${item.name}」工作台`"
                  @click="openStudio(item)"
                  @keydown.enter.prevent="openStudio(item)"
                >
                  <SystemPrototype :item="item" draft>
                    <template #draft>
                      <span class="inline-flex items-center gap-6px">
                        <ElIcon v-if="item.is_busy" class="is-loading"><Loading /></ElIcon>
                        {{ item.phase_label }}
                      </span>
                    </template>
                  </SystemPrototype>
                </div>

                <div class="sys-card__body">
                  <header class="sys-card__head">
                    <h3 class="sys-card__title" :title="item.name">{{ item.name }}</h3>
                    <ElTag size="small" effect="light" type="warning" round>
                      <ElIcon v-if="item.is_busy" class="is-loading mr-2px"><Loading /></ElIcon>
                      {{ item.phase_label }}
                    </ElTag>
                  </header>

                  <p class="sys-card__desc" :title="item.intent_text ?? ''">{{ item.intent_text || '还没说需求，打开工作台接着说' }}</p>

                  <ul v-if="stats(item).length" class="sys-card__stats">
                    <li v-for="s in stats(item)" :key="s.label">
                      <ElIcon :size="13"><component :is="s.icon" /></ElIcon>
                      <b>{{ s.n }}</b>
                      <span>{{ s.label }}</span>
                    </li>
                  </ul>
                  <p v-if="item.last_error" class="sys-card__error">{{ item.last_error }}</p>

                  <footer class="sys-card__foot">
                    <span class="sys-card__meta">
                      <template v-if="item.updated_at">更新于 {{ fmtTime(item.updated_at) }}</template>
                    </span>
                    <div class="sys-card__actions">
                      <ElButton v-if="can?.write" text type="danger" @click="onDiscard(item)">
                        <ElIcon class="mr-4px"><Delete /></ElIcon>
                        丢弃
                      </ElButton>
                      <ElButton type="primary" @click="openStudio(item)">
                        <ElIcon class="mr-4px"><Tickets /></ElIcon>
                        打开工作台
                      </ElButton>
                    </div>
                  </footer>
                </div>
              </article>
            </div>
            <div v-else class="ai-system__empty">
              <ElEmpty :image-size="72" description="没有正在生成的系统" />
            </div>
          </section>
        </div>
      </div>
    </ElCard>

    <ContextSettingsDialog ref="contextSettingsRef" />
    <AccessMembersDialog ref="membersRef" @open-permissions="onPermissions" />
    <FormPermissionsDialog ref="permissionsRef" />
    <ProductDialog ref="productRef" @saved="loadSystems" />
    <ReportsDrawer ref="reportsRef" :can-write="canInsightReport" />
  </div>
</template>

<style scoped lang="scss">
:deep(.ai-system-card-body) {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-height: 0;
  padding: 0;
  overflow: hidden;
}

/* 与 CUBE 系统设置页那个入口按钮同一条蓝紫渐变，让人一眼认出这是同一件事 */
.ai-system__create {
  border: none;
  background: linear-gradient(135deg, #4f6bff 0%, #8b5cf6 100%);

  &:hover,
  &:focus {
    background: linear-gradient(135deg, #3f5bef 0%, #7b4ce6 100%);
  }
}

.ai-system__scroll {
  background: var(--el-fill-color-extra-light, #fafbfd);
}

.ai-system__page {
  width: 100%;
  max-width: 1240px;
  min-height: 100%;
  margin: 0 auto;
  padding: 24px 24px 32px;
}

.ai-system__section + .ai-system__section {
  margin-top: 36px;
}

.ai-system__section-head {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 14px;
}

.ai-system__section-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border-radius: 9px;
  color: #fff;

  &--managed {
    background: linear-gradient(135deg, #4f6bff 0%, #8b5cf6 100%);
  }

  &--draft {
    background: linear-gradient(135deg, #f59e0b 0%, #f97316 100%);
  }
}

.ai-system__section-title {
  display: flex;
  align-items: center;
  gap: 8px;
  margin: 0;
  font-size: 15px;
  font-weight: 600;
  line-height: 20px;
  color: var(--el-text-color-primary);
}

.ai-system__count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 20px;
  height: 18px;
  padding: 0 6px;
  font-size: 12px;
  font-weight: 600;
  line-height: 18px;
  color: var(--el-text-color-secondary);
  border-radius: 9px;
  background: var(--el-fill-color);
}

.ai-system__section-sub {
  margin: 2px 0 0;
  font-size: 12px;
  line-height: 16px;
  color: var(--el-text-color-secondary);
}

.ai-system__list {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.ai-system__empty {
  padding: 8px 0;
  border: 1px dashed var(--el-border-color);
  border-radius: 12px;
  background: var(--el-bg-color);
}

/* ---------- 横版卡片 ---------- */

.sys-card {
  display: flex;
  gap: 22px;
  padding: 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 14px;
  background: var(--el-bg-color);
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
  transition:
    box-shadow 0.2s ease,
    border-color 0.2s ease,
    transform 0.2s ease;

  &:hover {
    border-color: var(--el-color-primary-light-7);
    box-shadow: 0 10px 30px -14px rgba(79, 107, 255, 0.35);
    transform: translateY(-1px);
  }

  &--draft {
    border-style: dashed;
    background: linear-gradient(180deg, #fffdf8 0%, var(--el-bg-color) 60%);

    &:hover {
      border-color: #fbbf24;
      box-shadow: 0 10px 30px -14px rgba(245, 158, 11, 0.35);
    }
  }
}

.sys-card__media {
  flex-shrink: 0;
  width: 296px;
  cursor: pointer;
  border-radius: 10px;
  outline: none;

  &:focus-visible {
    box-shadow: 0 0 0 2px var(--el-color-primary-light-5);
  }
}

.sys-card__body {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
  padding: 2px 4px 0 0;
}

.sys-card__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-bottom: 8px;
}

.sys-card__title {
  margin: 0;
  overflow: hidden;
  font-size: 17px;
  font-weight: 600;
  line-height: 24px;
  color: var(--el-text-color-primary);
  white-space: nowrap;
  text-overflow: ellipsis;
  max-width: 100%;
}

.sys-card__desc {
  display: -webkit-box;
  margin: 0 0 12px;
  overflow: hidden;
  font-size: 13px;
  line-height: 20px;
  color: var(--el-text-color-secondary);
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
}

.sys-card__stats {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 10px;
  margin: 0 0 14px;
  padding: 0;
  list-style: none;

  li {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    height: 26px;
    padding: 0 10px;
    font-size: 12px;
    color: var(--el-text-color-regular);
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 13px;
    background: var(--el-fill-color-extra-light);

    .el-icon {
      color: var(--el-text-color-secondary);
    }

    b {
      font-weight: 600;
      color: var(--el-text-color-primary);
      font-variant-numeric: tabular-nums;
    }
  }
}

.sys-card__error {
  margin: -6px 0 12px;
  overflow: hidden;
  font-size: 12px;
  line-height: 18px;
  color: var(--el-color-danger);
  white-space: nowrap;
  text-overflow: ellipsis;
}

.sys-card__foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 10px 16px;
  margin-top: auto;
  padding-top: 12px;
  border-top: 1px solid var(--el-border-color-extra-light);
}

.sys-card__meta {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
  white-space: nowrap;
}

.sys-card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-left: auto;

  .el-button + .el-button {
    margin-left: 0;
  }
}

.sys-card__insight {
  border: none;
  background: linear-gradient(135deg, #4f6bff 0%, #8b5cf6 100%);

  &:hover,
  &:focus {
    background: linear-gradient(135deg, #3f5bef 0%, #7b4ce6 100%);
  }

  &.is-disabled {
    opacity: 0.5;
  }
}

@media (max-width: 860px) {
  .sys-card {
    flex-direction: column;
    gap: 14px;
  }

  .sys-card__media {
    width: 100%;
  }

  .ai-system__page {
    padding: 16px;
  }
}
</style>
